<?php

namespace App\Services\Combined;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Completed chopping output available to the existing Receive IDT / Stuffing window. */
class ChoppingHandoff
{
    public function sources(?string $date = null, bool $availableOnly = true): \Illuminate\Support\Collection
    {
        if (!Schema::hasTable('chopping_stuffing_receipts')) { return collect(); }
        $sources = DB::table('choppings as c')->join('upstream_orders as u', 'u.id', '=', 'c.upstream_order_id')
            ->join('bc_plan_orders as p', 'p.plan_no', '=', 'c.plan_order_no')
            ->where('c.status', 1)->where('c.output_kg', '>', 0)->where('u.process', 'Chopping')
            ->when($availableOnly, fn($q) => $q->where('p.status', 'open'))
            ->when($date, fn($q) => $q->whereDate('c.workdate', $date))
            ->orderBy('c.workdate')->orderBy('c.id')
            ->select('c.id as run_row_id', 'c.chopping_id', 'c.workdate', 'c.plan_order_no as plan_no', 'c.output_kg',
                'c.upstream_order_id', 'u.item_no', 'u.source_ids', 'u.source_key', 'u.batch_codes', 'u.planned_kg', 'p.status as plan_status')->get();
        $used = DB::table('chopping_stuffing_receipts')->groupBy('chopping_row_id')
            ->selectRaw('chopping_row_id, SUM(quantity_kg) as kg')->pluck('kg', 'chopping_row_id');
        return $sources->map(function ($s) use ($used) {
            $s->received_kg = (float) ($used[$s->run_row_id] ?? 0);
            $s->available_kg = max(0, round((float) $s->output_kg - $s->received_kg, 5));
            $link = OrderLinks::find('chopping_to_stuffing', 'run', $s->run_row_id)
                ?: OrderLinks::find('chopping_to_stuffing', 'local', $s->upstream_order_id);
            $s->linked = $link !== null || $s->received_kg > 0;
            $s->forward_group = $link->forward_group ?? null;
            $s->forward_keys = $link ? json_decode($link->forward_refs, true) : [];
            $s->linked_at = $link->linked_at ?? null;
            $s->targets = collect();
            foreach (DB::table('upstream_orders')->whereIn('id', json_decode($s->source_ids ?? '[]', true))->where('process', 'Stuffing')
                ->where('plan_no', $s->plan_no)->where('input_item', $s->item_no)->orderBy('id')->get() as $o) {
                $s->targets->push((object) ['key' => 'local:'.$o->id, 'id' => $o->id, 'kind' => 'local', 'plan_no' => $o->plan_no,
                    'batch_no' => $o->batch_no, 'planned_kg' => $o->planned_kg, 'input_kg' => $o->input_kg,
                    'remaining_kg' => max(0, $o->planned_kg - $o->input_kg), 'status' => $o->status,
                    'received_once' => (float) $o->input_kg > 0 || OrderLinks::find('stuffing_receipt', 'local', $o->id) !== null]);
            }
            if (str_starts_with($s->source_key, 'combined:')) {
                $o = DB::table('combined_orders')->where('id', (int) substr($s->source_key, 9))->where('plan_no', $s->plan_no)->first();
                if ($o) {
                    $s->targets->push((object) ['key' => 'combined:'.$o->id, 'id' => $o->id, 'kind' => 'combined', 'plan_no' => $o->plan_no,
                        'batch_no' => $o->batch_no, 'planned_kg' => $s->planned_kg, 'input_kg' => $o->input_kg,
                        'remaining_kg' => max(0, $s->planned_kg - $o->input_kg),
                        'status' => ['pending' => 'planned', 'stuffed' => 'in_progress', 'closed' => 'completed', 'cancelled' => 'cancelled'][$o->status],
                        'received_once' => (float) $o->input_kg > 0 || OrderLinks::find('stuffing_receipt', 'combined', $o->id) !== null]);
                }
            }
            $s->forward_targets = $s->targets->whereIn('key', $s->forward_keys)->values();
            $s->packing_group = null;
            foreach ($s->forward_targets as $target) {
                $packing = OrderLinks::find('stuffing_to_packing', $target->kind, $target->id);
                if ($packing) { $s->packing_group = $packing->forward_group; break; }
            }
            return $s;
        })->filter(fn($s) => !$availableOnly || (!$s->linked && $s->available_kg > 0.00001
            && $s->targets->contains(fn($o) => !$o->received_once && in_array($o->status, ['planned', 'in_progress']))))->values();
    }

    public function linked(?string $date = null): \Illuminate\Support\Collection
    {
        return $this->sources($date, false)->filter(fn($s) => $s->linked)->values();
    }

    public function receive(int $runId, array $keys, float $kg, int $user, ?string $shift = null, bool $manual = false): array
    {
        return DB::transaction(function () use ($runId, $keys, $kg, $user, $shift, $manual) {
            $run = DB::table('choppings')->where('id', $runId)->lockForUpdate()->first();
            abort_unless($run && (int) $run->status === 1 && $run->upstream_order_id, 422, 'Select a completed chopping run linked to this plan.');
            $source = $this->sources(null, false)->firstWhere('run_row_id', $runId);
            abort_unless($source && $source->plan_status === 'open', 409, 'This plan is not open for receipt.');
            DB::table('upstream_orders')->where('id', $run->upstream_order_id)->lockForUpdate()->first();
            abort_if(OrderLinks::find('chopping_to_stuffing', 'run', $runId)
                || OrderLinks::find('chopping_to_stuffing', 'local', $run->upstream_order_id), 409, 'This chopping order has already been received. Open its forward order from the linked list.');
            $targets = $source->targets->whereIn('key', $keys)->values();
            abort_unless(count(array_unique($keys)) === count($keys) && $targets->isNotEmpty() && $targets->count() === count($keys), 422, 'Choose stuffing batch IDs linked to this chopping run.');
            abort_unless($targets->every(fn($o) => in_array($o->status, ['planned', 'in_progress'])), 409, 'A selected stuffing order is already completed or cancelled.');
            foreach ($targets as $target) {
                $row = DB::table($target->kind === 'local' ? 'upstream_orders' : 'combined_orders')->where('id', $target->id)->lockForUpdate()->first();
                abort_if(!$row || (float) $row->input_kg > 0 || OrderLinks::find('stuffing_receipt', $target->kind, $target->id), 409, 'This stuffing order has already been received and cannot be linked again.');
            }
            abort_unless($kg > 0 && $kg <= $source->available_kg + 0.00001, 422, 'Receipt exceeds the available chopped mass.');
            if ($targets->first()->kind === 'local') {
                $transfers = (new UpstreamOrders())->weigh($targets->pluck('id')->all(), $kg, $user, $shift, true);
            } else {
                abort_unless($targets->count() === 1, 422);
                $order = app(CombinedOrders::class)->recordInput($targets->first()->id, $kg, Carbon::parse($source->workdate), $shift, $user, $manual);
                $transferId = DB::table('combined_order_weighings')->where('order_id', $order->id)->where('role', 'input')->orderByDesc('id')->value('idt_transfer_id');
                $transfers = [['order_id' => $order->id, 'transfer_id' => $transferId, 'kg' => $kg]];
            }
            foreach ($transfers as $transfer) {
                DB::table('chopping_stuffing_receipts')->insert(['chopping_row_id' => $runId, 'target_kind' => $targets->first()->kind,
                    'target_id' => $transfer['order_id'], 'idt_transfer_id' => $transfer['transfer_id'], 'quantity_kg' => $transfer['kg'], 'created_at' => now(), 'updated_at' => now()]);
                DB::table('idt_transfers')->where('id', $transfer['transfer_id'])->update(['manual_weight' => $manual ? 1 : 0]);
            }
            $group = 'STF-RUN-'.$runId;
            OrderLinks::create('chopping_to_stuffing', 'run', $runId, $group, $keys, $user);
            OrderLinks::create('chopping_to_stuffing', 'local', $run->upstream_order_id, $group, $keys, $user);
            foreach ($targets as $target) {
                OrderLinks::create('stuffing_receipt', $target->kind, $target->id, $group, [$runId], $user);
            }
            return ['plan_no' => $source->plan_no, 'workdate' => substr($source->workdate, 0, 10), 'run_id' => $runId];
        });
    }
}
