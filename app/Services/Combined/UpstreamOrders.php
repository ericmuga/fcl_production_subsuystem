<?php

namespace App\Services\Combined;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Local production requirements. Generation never publishes orders to BC. */
class UpstreamOrders
{
    public function listing(string $process, string $date)
    {
        if (!Schema::hasTable('upstream_orders')) { return collect(); }
        $rows = DB::table('upstream_orders')->where('process', $process)->whereDate('workdate', $date)->orderBy('plan_no')->orderBy('id')->get();
        $parents = DB::table('bc_plan_orders')->whereIn('plan_no', $rows->pluck('plan_no'))->pluck('status', 'plan_no');
        return $rows->map(function ($o) use ($parents) {
            if (!isset($parents[$o->plan_no]) || in_array($parents[$o->plan_no], ['withdrawn', 'cancelled'])) { $o->status = 'cancelled'; }
            elseif ($parents[$o->plan_no] === 'closed') { $o->status = 'completed'; }
            return $o;
        });
    }

    public function stuffing(string $date, int $user): array
    {
        return DB::transaction(function () use ($date, $user) {
            $result = ['created' => 0, 'skipped' => 0];
            $plans = DB::table('bc_plan_orders')->whereDate('plan_date', $date)->where('status', 'open')->where('process', 'Packing')->get();
            foreach ($plans as $plan) {
                DB::table('bc_plan_orders')->where('plan_no', $plan->plan_no)->lockForUpdate()->first();
                // An excluded legacy generator recipe has passed structural validation; review/held recipes have not.
                $recipe = DB::table('combined_recipes')->where('packed_item', $plan->item_no)->whereIn('status', ['ok', 'excluded'])
                    ->whereNotIn('code', array_keys(config('combined_held', [])))
                    ->where('mass_qty', '>', 0)->where('batch_size', '>', 0)
                    ->orderByRaw('CASE WHEN location_code = ? THEN 0 ELSE 1 END', [$plan->bc_location_code ?: $plan->location_code])->orderBy('code')->first();
                if (!$recipe) { $result['skipped']++; continue; }
                $batches = DB::table('bc_plan_batches')->where('plan_no', $plan->plan_no)->where('wms_status', 'pending')->orderBy('batch_no')->get();
                foreach ($batches as $batch) {
                    if (DB::table('combined_order_batches')->where('batch_code', $batch->batch_code)->exists()
                        || DB::table('upstream_orders')->where('source_key', 'packing:'.$batch->batch_code)->exists()) { continue; }
                    DB::table('upstream_orders')->insert([
                        'process' => 'Stuffing', 'source_key' => 'packing:'.$batch->batch_code, 'plan_no' => $plan->plan_no, 'workdate' => $date,
                        'item_no' => $recipe->filled_item, 'input_item' => $recipe->mass_item, 'recipe_code' => $recipe->code,
                        'batch_no' => CombinedOrders::prefix(Carbon::parse($date)).$batch->id, 'batch_codes' => json_encode([$batch->batch_code]),
                        'planned_kg' => round((float) $batch->quantity_base * $recipe->mass_qty / $recipe->batch_size, 5),
                        'status' => 'planned', 'created_by' => $user, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $result['created']++;
                }
            }
            return $result;
        });
    }

    public function chopping(string $date, int $multiple, int $user): int
    {
        return DB::transaction(function () use ($date, $multiple, $user) {
            $created = 0;
            $sources = $this->listing('Stuffing', $date)->whereNotIn('status', ['cancelled']);
            $used = $this->listing('Chopping', $date)->flatMap(fn($o) => json_decode($o->source_ids ?? '[]', true))->flip();
            foreach ($sources->reject(fn($o) => isset($used[$o->id]))->groupBy(fn($o) => $o->plan_no.'|'.$o->input_item) as $group) {
                foreach ($group->chunk($multiple) as $pair) {
                    $first = $pair->first();
                    $plan = DB::table('bc_plan_orders')->where('plan_no', $first->plan_no)->lockForUpdate()->first();
                    if (!$plan || in_array($plan->status, ['closed', 'withdrawn', 'cancelled'])) { continue; }
                    $template = DB::table('template_lines')->where('type', 'Output')->where('item_code', $first->input_item)->orderBy('template_no')->value('template_no');
                    if (!$template) { continue; }
                    $ids = $pair->pluck('id')->map(fn($id) => (int) $id)->all();
                    // Recheck after the plan lock: two generation requests must not claim overlapping batches.
                    if (DB::table('station_order_links')->where('stage', 'chopping_requirement')->where('source_kind', 'local')->whereIn('source_id', $ids)->exists()) { continue; }
                    $key = 'stuffing:'.implode(',', $ids);
                    if (DB::table('upstream_orders')->where('source_key', $key)->exists()) { continue; }
                    $choppingOrder = DB::table('upstream_orders')->insertGetId([
                        'process' => 'Chopping', 'source_key' => $key, 'source_ids' => json_encode($ids), 'plan_no' => $first->plan_no,
                        'workdate' => $date, 'item_no' => $first->input_item, 'recipe_code' => $template,
                        'batch_no' => $first->batch_no, 'batch_codes' => json_encode($pair->flatMap(fn($o) => json_decode($o->batch_codes, true))->all()),
                        'planned_kg' => $pair->sum('planned_kg'), 'status' => 'planned', 'created_by' => $user, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    foreach ($ids as $parent) { OrderLinks::create('chopping_requirement', 'local', $parent, 'CHOP-'.$choppingOrder, [$choppingOrder], $user); }
                    $created++;
                }
            }
            foreach (DB::table('combined_orders as o')->join('combined_recipes as r', 'r.code', '=', 'o.recipe_code')
                ->whereDate('o.plan_date', $date)->whereIn('o.status', ['pending', 'stuffed'])->select('o.*', 'r.mass_qty', 'r.batch_size')->get() as $o) {
                $plan = DB::table('bc_plan_orders')->where('plan_no', $o->plan_no)->lockForUpdate()->first();
                if (!$plan || $plan->status !== 'open' || DB::table('upstream_orders')->where('source_key', 'combined:'.$o->id)->exists()) { continue; }
                $template = DB::table('template_lines')->where('type', 'Output')->where('item_code', $o->mass_item)->orderBy('template_no')->value('template_no');
                if (!$template || $o->batch_size <= 0) { continue; }
                DB::table('upstream_orders')->insert(['process' => 'Chopping', 'source_key' => 'combined:'.$o->id, 'source_ids' => '[]',
                    'plan_no' => $o->plan_no, 'workdate' => $date, 'item_no' => $o->mass_item, 'recipe_code' => $template, 'batch_no' => $o->batch_no,
                    'batch_codes' => json_encode(DB::table('combined_order_batches')->where('order_id', $o->id)->pluck('batch_code')->all()),
                    'planned_kg' => round($o->planned_kg * $o->mass_qty / $o->batch_size, 5), 'status' => 'planned', 'created_by' => $user,
                    'created_at' => now(), 'updated_at' => now()]);
                $created++;
            }
            return $created;
        });
    }

    /** A single scale weighing can cover any selected compatible batches. */
    public function weigh(array $ids, float $kg, int $user, ?string $shift = null, bool $fromCompletedChopping = false): array
    {
        return DB::transaction(function () use ($ids, $kg, $user, $shift, $fromCompletedChopping) {
            $orders = DB::table('upstream_orders')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            abort_unless($kg > 0 && $orders->count() === count(array_unique($ids)) && $orders->isNotEmpty(), 422);
            abort_unless($orders->every(fn($o) => $o->process === 'Stuffing' && $o->status === 'planned' && (float) $o->input_kg === 0.0 && (float) $o->output_kg === 0.0)
                && $orders->pluck('plan_no')->unique()->count() === 1 && $orders->pluck('input_item')->unique()->count() === 1, 422, 'Select open stuffing batches of the same plan and mass.');
            $plan = DB::table('bc_plan_orders')->where('plan_no', $orders->first()->plan_no)->first();
            abort_unless($plan && $plan->status === 'open', 409, 'This plan is not open.');
            $remaining = $orders->sum(fn($o) => max(0, $o->planned_kg - $o->input_kg));
            abort_unless($fromCompletedChopping || ($remaining > 0 && $kg <= $remaining + 0.00001), 422, 'The weighing exceeds the selected batches remaining planned quantity.');
            $weights = $orders->mapWithKeys(fn($o) => [$o->id => $remaining > 0 ? max(0, $o->planned_kg - $o->input_kg) : (float) $o->planned_kg]);
            $weightTotal = $weights->sum();
            abort_unless($weightTotal > 0, 422, 'Selected batches have no planned allocation.');
            $allocated = 0;
            $transfers = [];
            foreach ($orders as $index => $o) {
                $share = $index === $orders->count() - 1 ? round($kg - $allocated, 5) : round($kg * $weights[$o->id] / $weightTotal, 5);
                $allocated += $share;
                $transferId = DB::table('idt_transfers')->insertGetId(['product_code' => $o->input_item, 'output_item' => $o->item_no, 'batch_no' => $o->batch_no,
                    'total_weight' => $share, 'receiver_total_weight' => $share, 'user_id' => $user, 'received_by' => $user,
                    'location_code' => '', 'transfer_from' => '', 'transfer_type' => 0, 'shift' => $shift, 'created_at' => now()]);
                DB::table('upstream_orders')->where('id', $o->id)->update(['input_kg' => round($o->input_kg + $share, 5), 'status' => 'in_progress', 'updated_at' => now()]);
                DB::table('bc_plan_batches')->whereIn('batch_code', json_decode($o->batch_codes, true))->where('wms_status', 'pending')
                    ->update(['wms_status' => 'in_progress', 'wms_order_no' => 'UP'.$o->id, 'updated_at' => now()]);
                $transfers[] = ['order_id' => $o->id, 'transfer_id' => $transferId, 'kg' => $share];
            }
            return $transfers;
        });
    }
}
