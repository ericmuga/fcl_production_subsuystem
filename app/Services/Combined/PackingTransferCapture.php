<?php

namespace App\Services\Combined;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Plan context for the existing sausage IDT form. */
class PackingTransferCapture
{
    public const STATES = ['pending_receipt' => 'Pending stuffing receipt', 'ready_for_packing' => 'Ready for packing', 'in_progress' => 'Part packed', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];

    public function queue(?string $date = null): \Illuminate\Support\Collection
    {
        $plans = DB::table('bc_plan_orders as p')->where('p.process', 'Packing')
            ->when($date, fn($q) => $q->whereDate('p.plan_date', $date))
            ->where(function ($q) {
                $q->whereExists(fn($s) => $s->selectRaw('1')->from('upstream_orders as u')->whereColumn('u.plan_no', 'p.plan_no')
                    ->where('u.process', 'Stuffing'))
                  ->orWhereExists(fn($s) => $s->selectRaw('1')->from('combined_orders as o')->whereColumn('o.plan_no', 'p.plan_no'));
            })->orderBy('p.plan_date')->orderBy('p.plan_no')->pluck('p.plan_no');
        return $plans->map(fn($no) => $this->context($no));
    }

    public function ready(?string $date = null): \Illuminate\Support\Collection
    {
        return $this->queue($date)->map(function ($context) {
            $context['incoming'] = $context['incoming']->whereIn('packing_state', ['ready_for_packing', 'in_progress'])->values();
            return $context;
        })->filter(fn($c) => $c['incoming']->isNotEmpty())->values();
    }

    public function context(string $planNo, array $selected = []): array
    {
        $plan = DB::table('bc_plan_orders')->where('plan_no', $planNo)->first();
        abort_unless($plan && ($plan->process ?? '') === 'Packing', 404);
        $incoming = collect();
        if (Schema::hasTable('upstream_orders')) {
            foreach (DB::table('upstream_orders')->where('plan_no', $planNo)->where('process', 'Stuffing')->orderBy('id')->get() as $o) {
                $incoming->push((object) ['key' => 'local:'.$o->id, 'kind' => 'local', 'id' => $o->id, 'batch_no' => $o->batch_no,
                    'batch_codes' => json_decode($o->batch_codes, true), 'planned_kg' => $o->planned_kg, 'input_kg' => $o->input_kg,
                    'output_kg' => $o->output_kg, 'status' => $o->status]);
            }
        }
        foreach (DB::table('combined_orders')->where('plan_no', $planNo)->orderBy('id')->get() as $o) {
            $incoming->push((object) ['key' => 'combined:'.$o->id, 'kind' => 'combined', 'id' => $o->id, 'batch_no' => $o->batch_no,
                'batch_codes' => DB::table('combined_order_batches')->where('order_id', $o->id)->pluck('batch_code')->all(),
                'planned_kg' => $o->planned_kg, 'input_kg' => $o->input_kg, 'output_kg' => $o->output_kg,
                'status' => ['pending' => 'planned', 'stuffed' => 'in_progress', 'closed' => 'completed', 'cancelled' => 'cancelled'][$o->status]]);
        }
        foreach ($incoming as $o) {
            if (in_array($plan->status, ['withdrawn', 'cancelled'])) { $o->status = 'cancelled'; }
            elseif ($plan->status === 'closed') { $o->status = 'completed'; }
            $o->packing_state = in_array($o->status, ['completed', 'cancelled']) ? $o->status
                : ((float) $o->input_kg <= 0 ? 'pending_receipt' : ((float) $o->output_kg > 0 ? 'in_progress' : 'ready_for_packing'));
        }
        if (!$selected) {
            $ready = $incoming->filter(fn($o) => $o->status === 'in_progress' && $o->input_kg > $o->output_kg);
            $first = $ready->first();
            $selected = $first ? ($first->kind === 'combined' ? [$first->key] : $ready->where('kind', 'local')->take(2)->pluck('key')->all()) : [];
        }
        $chosen = $incoming->whereIn('key', $selected)->values();
        abort_unless($chosen->count() === count(array_unique($selected)), 422, 'Select incoming batches belonging to this plan.');
        $stats = array_fill_keys(['planned', 'in_progress', 'completed', 'cancelled'], 0);
        foreach ($incoming as $o) { $stats[$o->status]++; }
        return compact('plan', 'incoming', 'chosen', 'selected', 'stats');
    }

    public function save(array $data, int $user): array
    {
        return DB::transaction(function () use ($data, $user) {
            $context = $this->context($data['plan_no'], $data['incoming']);
            $plan = DB::table('bc_plan_orders')->where('plan_no', $data['plan_no'])->lockForUpdate()->first();
            abort_unless($plan->status === 'open', 409, 'This plan is not open for capture.');
            $selected = $context['chosen'];
            abort_unless($selected->isNotEmpty(), 422, 'Select incoming stuffing batches first.');
            abort_if($selected->contains('kind', 'combined') && $selected->count() > 1, 422,
                'Select one combined order at a time; it already groups its planned batches.');
            foreach ($selected as $o) {
                $locked = DB::table($o->kind === 'local' ? 'upstream_orders' : 'combined_orders')->where('id', $o->id)->lockForUpdate()->first();
                abort_unless($locked && in_array($locked->status, $o->kind === 'local' ? ['in_progress'] : ['stuffed']), 409, 'An incoming batch is already completed, cancelled or has not been weighed.');
                $o->input_kg = (float) $locked->input_kg;
                $o->output_kg = (float) $locked->output_kg;
                $batches = DB::table('bc_plan_batches')->whereIn('batch_code', $o->batch_codes)->lockForUpdate()->get();
                abort_unless($batches->count() === count($o->batch_codes) && $batches->every(fn($b) => $b->plan_no === $plan->plan_no && in_array($b->wms_status, ['pending', 'in_progress'])), 409, 'An incoming plan batch is no longer available.');
            }
            $item = DB::table('items')->where('code', $plan->item_no)->first();
            abort_unless($item && $item->qty_per_unit_of_measure > 0, 422, 'This product has no unit weight.');
            $perCrate = $data['for_export'] === '1' ? ($data['unit_crate_count'] ?? $item->unit_count_per_crate) : $item->unit_count_per_crate;
            $loose = (int) ($data['incomplete_pieces'] ?? 0);
            $diff = $data['total_crates'] - $data['full_crates'];
            abort_unless($perCrate > 0 && in_array($diff, [0, 1]) && ($diff === 0 ? $loose === 0 : ($loose > 0 && $loose < $perCrate)), 422, 'Check full and incomplete crates.');
            $pieces = $data['full_crates'] * $perCrate + $loose;
            $kg = round($pieces * $item->qty_per_unit_of_measure, 5);
            $remaining = $selected->sum(fn($o) => max(0, $o->input_kg - $o->output_kg));
            abort_unless($remaining > 0 && $kg > 0 && $kg <= $remaining + (float) config('combined.output_tolerance_kg'), 422, 'The transfer exceeds the selected incoming batches remaining weight.');
            $first = $selected->first();
            $location = $data['for_export'] === '1' ? '3600' : '3535';
            $transfer = DB::table('idt_transfers')->insertGetId([
                'filter1' => $first->batch_no, 'product_code' => $plan->item_no, 'batch_no' => $first->batch_no,
                'transfer_from' => '2055', 'location_code' => $location, 'chiller_code' => $data['chiller_code'],
                'total_crates' => $data['total_crates'], 'full_crates' => $data['full_crates'], 'incomplete_crate_pieces' => $loose,
                'total_pieces' => $pieces, 'total_weight' => $kg, 'transfer_type' => $data['for_export'], 'user_id' => $user,
                'description' => $data['desc'] ?? null, 'order_no' => $data['order_no'] ?? null, 'shift' => $data['shift'] ?? null, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $last = empty($data['more_transfers']);
            $combined = null;
            $allocated = 0;
            foreach ($selected as $index => $o) {
                $share = $index === $selected->count() - 1 ? round($kg - $allocated, 5)
                    : round($kg * max(0, $o->input_kg - $o->output_kg) / $remaining, 5);
                $allocated += $share;
                DB::table('packing_plan_transfers')->insert(['transfer_id' => $transfer, 'plan_no' => $plan->plan_no, 'incoming_kind' => $o->kind,
                    'incoming_id' => $o->id, 'batch_codes' => json_encode($o->batch_codes), 'quantity_kg' => $share, 'created_at' => now(), 'updated_at' => now()]);
                if ($o->kind === 'combined') {
                    $combined = app(CombinedOrders::class)->linkOutput($o->id, $transfer, $last, $data['shift'] ?? null, $user);
                } else {
                    DB::table('upstream_orders')->where('id', $o->id)->update(['output_kg' => round($o->output_kg + $share, 5), 'status' => $last ? 'completed' : 'in_progress', 'updated_at' => now()]);
                    DB::table('bc_plan_batches')->whereIn('batch_code', $o->batch_codes)->update(['wms_status' => $last ? 'completed' : 'in_progress', 'updated_at' => now()]);
                }
            }
            return ['transfer_id' => $transfer, 'completed' => $last, 'combined' => $combined];
        });
    }
}
