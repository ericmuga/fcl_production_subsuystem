<?php

namespace App\Services\Combined;

use App\Services\BcPlans\EndOfDay;
use App\Services\BcPlans\ExecutionPublisher;
use App\Services\BcPlans\PlanResolver;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * One production order from stuffing to packing.
 *
 *   pending  made from the free batches of an open BC plan (batch_multiple batches per order)
 *   stuffed  the stuffing station has weighed the mass (input)
 *   closed   packing captured the last transfer to dispatch (output): the order is final and goes to BC
 *
 * The lines are generated_production_orders rows (process "Combined"). Until the order is closed they are a preview:
 * no transaction id and no plan no., so nothing sends them to BC or counts them as produced.
 */
class CombinedOrders
{
    public const PROCESS = 'Combined';

    public static function enabled(): bool
    {
        return (bool) config('combined.enabled');
    }

    // ---------------- recipes ----------------

    /** The usable recipe for a packed item, for this dispatch location when there is one. */
    public function recipe(string $item, ?string $mass = null, ?string $location = null): ?object
    {
        return DB::table('combined_recipes')->where('packed_item', $item)->where('status', 'ok')
            ->when($mass, fn($q) => $q->where('mass_item', $mass))
            ->orderByRaw('CASE WHEN location_code = ? THEN 0 WHEN location_code = ? THEN 1 ELSE 2 END', [(string) $location, '3535'])
            ->orderBy('code')->first();
    }

    /** Stuffing weighings for this product are taken on the stuffing station, so the old generator leaves them. */
    public static function covers(?string $mass, ?string $packed): bool
    {
        return self::enabled() && $mass && $packed && DB::table('combined_recipes')->where('status', 'ok')
            ->where('mass_item', $mass)->where('packed_item', $packed)->exists();
    }

    /** The idt_transfers line belongs to a combined order. */
    public static function owns(int $transferId): bool
    {
        return self::enabled() && DB::table('combined_order_weighings')->where('idt_transfer_id', $transferId)->exists();
    }

    /** The BC batch is being made on a combined order. */
    public static function ownsBatch(string $batchCode): bool
    {
        return self::enabled() && DB::table('combined_order_batches AS b')->join('combined_orders AS o', 'o.id', '=', 'b.order_id')
            ->where('b.batch_code', $batchCode)->where('o.status', '<>', 'cancelled')->exists();
    }

    // ---------------- batch numbers ----------------

    /** Day + month letter as Helpers::generateIdtBatch (30 November = 30L; there is no i), but for the order's own date. */
    public static function prefix(Carbon $date): string
    {
        return $date->format('d') . strtoupper('abcdefghjklmn'[$date->month - 1]);
    }

    /** Next number for this mass and day, after the ones already used here or typed on the old stuffing screen. */
    private function nextSeq(string $mass, Carbon $date): int
    {
        $prefix = self::prefix($date);
        $used = (int) DB::table('combined_orders')->where('mass_item', $mass)->where('production_date', $date->toDateString())
            ->where('status', '<>', 'cancelled')->max('batch_seq');
        $typed = DB::table('idt_transfers')->where('product_code', $mass)->where('batch_no', 'like', $prefix . '%')
            ->where('created_at', '>=', $date->copy()->subDays(2))->where('created_at', '<', $date->copy()->addDays(3))->pluck('batch_no')
            ->map(fn($b) => ctype_digit($n = substr($b, strlen($prefix))) ? (int) $n : 0)->max();
        return max($used, (int) $typed) + 1;
    }

    private function number(string $mass, Carbon $date): array
    {
        $seq = $this->nextSeq($mass, $date);
        return ['production_date' => $date->toDateString(), 'batch_seq' => $seq, 'batch_no' => self::prefix($date) . $seq];
    }

    // ---------------- shifts ----------------

    public static function currentShift(?Carbon $at = null): ?string
    {
        $t = ($at ?? now())->format('H:i');
        foreach (config('combined.shifts') as $code => $s) {
            $in = $s['from'] <= $s['to'] ? ($t >= $s['from'] && $t < $s['to']) : ($t >= $s['from'] || $t < $s['to']);
            if ($in) {
                return $code;
            }
        }
        return null;
    }

    private function shift(?string $shift): ?string
    {
        if ($shift !== null && !isset(config('combined.shifts')[$shift])) {
            throw new CombinedOrderException("Unknown shift {$shift}.");
        }
        return $shift;
    }

    public function setShift(array $ids, string $shift): int
    {
        return DB::table('combined_orders')->whereIn('id', $ids)->where('status', '<>', 'cancelled')
            ->update(['shift' => $this->shift($shift), 'updated_at' => now()]);
    }

    // ---------------- planning: plan batches -> pending orders ----------------

    public static function multiple(): int
    {
        return max(1, (int) DB::table('combined_settings')->where('key', 'batch_multiple')->value('value'));
    }

    /** All planning runs one at a time: numbers and batches are handed out under this lock. */
    private function lock(): int
    {
        return max(1, (int) DB::table('combined_settings')->where('key', 'batch_multiple')->lockForUpdate()->value('value'));
    }

    /**
     * Combine the split batches of every plan: each order not started yet is remade with $multiple batches
     * (80 kg x 2 = 160 kg, half as many orders). Started and converted orders keep theirs. 1 = as split by BC.
     * BC's own batches are not changed, so this can be set back at any time.
     */
    public function combine(int $multiple, ?int $userId): array
    {
        if ($multiple < 1 || $multiple > config('combined.max_multiple')) {
            throw new CombinedOrderException('Choose a multiple from 1 to ' . config('combined.max_multiple') . '.');
        }
        DB::table('combined_settings')->where('key', 'batch_multiple')
            ->update(['value' => (string) $multiple, 'updated_by' => $userId, 'updated_at' => now()]);
        return $this->plan();
    }

    /**
     * Make the pending orders match the open BC plans. Safe to run any time: unchanged orders keep their number.
     *
     * @return array{created:int,removed:int,kept:int,no_recipe:string[]}
     */
    public function plan(): array
    {
        return DB::transaction(function () {
            $multiple = $this->lock();
            $stats = ['created' => 0, 'removed' => 0, 'kept' => 0, 'no_recipe' => []];
            $today = today();
            $plans = DB::table('bc_plan_orders')->where('status', 'open')
                ->whereIn('item_no', fn($q) => $q->from('combined_recipes')->select('packed_item'))
                ->whereBetween('plan_date', [$today->copy()->subDays(config('combined.days_back'))->toDateString(),
                    $today->copy()->addDays(config('combined.days_ahead'))->toDateString()])
                ->orderBy('plan_date')->orderBy('plan_no')->get();

            // Untouched orders only; anything stuffed, converted or closed is left alone.
            $pending = DB::table('combined_orders')->where('status', 'pending')->whereNull('converted_at')->get();
            $members = DB::table('combined_order_batches')->get()->groupBy('order_id');
            $held = $members->except($pending->pluck('id')->all())->flatten(1)->pluck('batch_code')->flip();
            $localBatches = \Illuminate\Support\Facades\Schema::hasTable('upstream_orders')
                ? DB::table('upstream_orders')->where('process', 'Stuffing')->where('status', '<>', 'cancelled')->pluck('batch_codes')
                    ->flatMap(fn($codes) => json_decode($codes, true))->flip() : collect();
            $signature = fn($batches) => collect($batches)->map(fn($b) => $b->batch_code . '=' . round((float) $b->quantity_base, 3))->sort()->implode(',');

            $wanted = [];
            foreach ($plans as $plan) {
                $recipe = $this->recipe($plan->item_no, null, $plan->bc_location_code ?: $plan->location_code);
                if (!$recipe) {
                    $stats['no_recipe'][] = "{$plan->plan_no} {$plan->item_no}";
                    continue;
                }
                $free = DB::table('bc_plan_batches')->where('plan_no', $plan->plan_no)->where('wms_status', 'pending')
                    ->whereNull('wms_order_no')->where('quantity_base', '>', 0)->orderBy('plan_line_no')->orderBy('batch_no')->get()
                    ->reject(fn($b) => isset($held[$b->batch_code]) || isset($localBatches[$b->batch_code]))->values();
                foreach ($free->chunk($multiple) as $group) {
                    $wanted[$plan->plan_no . '|' . $recipe->code . '|' . $signature($group)] = [$plan, $recipe, $group];
                }
            }

            $shifts = [];
            foreach ($pending as $o) {
                $batches = $members[$o->id] ?? collect();
                $key = $o->plan_no . '|' . $o->recipe_code . '|' . $signature($batches);
                if (isset($wanted[$key])) {
                    unset($wanted[$key]);
                    $stats['kept']++;
                    continue;
                }
                foreach ($batches as $b) {
                    $shifts[$b->batch_code] = $o->shift; // a shift already marked survives the re-cut
                }
                $this->delete($o->id);
                $stats['removed']++;
            }

            foreach ($wanted as [$plan, $recipe, $group]) {
                $date = Carbon::parse($plan->plan_date)->max($today);
                $id = $this->insert([
                    'plan_no' => $plan->plan_no, 'plan_date' => substr((string) $plan->plan_date, 0, 10),
                    'shift' => $group->map(fn($b) => $shifts[$b->batch_code] ?? null)->filter()->first(),
                    'planned_item' => $plan->item_no, 'item_no' => $plan->item_no, 'mass_item' => $recipe->mass_item,
                    'recipe_code' => $recipe->code, 'planned_kg' => round($group->sum('quantity_base'), 5), 'status' => 'pending',
                ] + $this->number($recipe->mass_item, $date));
                $this->attach($id, $group);
                $stats['created']++;
            }
            return $stats;
        });
    }

    private function insert(array $row): int
    {
        $id = DB::table('combined_orders')->insertGetId($row + ['created_at' => now(), 'updated_at' => now()]);
        DB::table('combined_orders')->where('id', $id)->update(['order_no' => 'WC' . $id]);
        return $id;
    }

    private function attach(int $orderId, $batches): void
    {
        foreach ($batches as $b) {
            DB::table('combined_order_batches')->insert(['order_id' => $orderId, 'batch_code' => $b->batch_code,
                'quantity_base' => $b->quantity_base, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** Only ever called for pending orders: nothing was weighed on them. */
    private function delete(int $orderId): void
    {
        DB::table('combined_order_batches')->where('order_id', $orderId)->delete();
        DB::table('combined_orders')->where('id', $orderId)->where('status', 'pending')->delete();
    }

    // ---------------- station 1: stuffing (input) ----------------

    private function locked(int $id): object
    {
        $this->lock();
        $o = DB::table('combined_orders')->where('id', $id)->lockForUpdate()->first();
        if (!$o) {
            throw new CombinedOrderException('This order was re-planned: refresh the list and pick it again.');
        }
        return $o;
    }

    private function requireOpenPlan(object $o): void
    {
        $status = $o->plan_no ? DB::table('bc_plan_orders')->where('plan_no', $o->plan_no)->value('status') : 'open';
        if ($status !== 'open') {
            throw new CombinedOrderException("BC order {$o->plan_no} is " . ($status ? str_replace('_', ' ', $status) : 'missing') . ': it takes no more weighings.');
        }
    }

    /** Save a stuffing weighing: an idt_transfers line as today, and the order's input. */
    public function recordInput(int $id, float $netKg, Carbon $date, ?string $shift, int $userId, bool $manual): object
    {
        if ($netKg <= 0) {
            throw new CombinedOrderException('The net weight must be more than zero.');
        }
        return DB::transaction(function () use ($id, $netKg, $date, $shift, $userId, $manual) {
            $o = $this->locked($id);
            if ($o->status !== 'pending' || (float) $o->input_kg > 0) {
                throw new CombinedOrderException("Order {$o->order_no} is {$o->status}.");
            }
            if ((float) $o->output_kg > 0) {
                throw new CombinedOrderException("Batch {$o->batch_no} is already being packed: start the next batch.");
            }
            $this->requireOpenPlan($o);
            $update = ['shift' => $this->shift($shift) ?? $o->shift, 'status' => 'stuffed', 'updated_at' => now()];
            if ($o->status === 'pending') {
                $this->claim($o);
                // The batch number says when it was made: made on another day than planned, it takes that day's number.
                if (substr((string) $o->production_date, 0, 10) !== $date->toDateString()) {
                    $update += $this->number($o->mass_item, $date);
                }
            }
            $batchNo = $update['batch_no'] ?? $o->batch_no;
            $transferId = DB::table('idt_transfers')->insertGetId([
                'product_code' => $o->mass_item, 'location_code' => '', 'total_weight' => $netKg, 'transfer_from' => '',
                'batch_no' => $batchNo, 'output_item' => $o->item_no, 'manual_weight' => $manual ? 1 : 0, 'user_id' => $userId,
                'receiver_total_weight' => $netKg, 'received_by' => $userId, 'transfer_type' => 0,
            ]);
            $this->weighing($o, 'input', $transferId, $o->mass_item, null, $netKg, $shift, $userId);
            DB::table('combined_orders')->where('id', $id)->update($update + ['input_kg' => round((float) $o->input_kg + $netKg, 5)]);
            return $this->preview($id);
        });
    }

    private function weighing(object $o, string $role, int $transferId, string $item, ?string $location, float $kg, ?string $shift, int $userId): void
    {
        DB::table('combined_order_weighings')->insert([
            'order_id' => $o->id, 'role' => $role, 'idt_transfer_id' => $transferId, 'item_no' => $item, 'location_code' => $location,
            'kg' => $kg, 'shift' => $this->shift($shift), 'user_id' => $userId, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Take the order's BC batches, so no other screen starts them. */
    private function claim(object $o): void
    {
        $codes = DB::table('combined_order_batches')->where('order_id', $o->id)->pluck('batch_code');
        if ($codes->isEmpty()) {
            return;
        }
        $n = DB::table('bc_plan_batches')->whereIn('batch_code', $codes)->where('wms_status', 'pending')->whereNull('wms_order_no')
            ->update(['wms_status' => 'in_progress', 'wms_order_no' => $o->order_no, 'updated_at' => now()]);
        if ($n !== $codes->count()) {
            throw new CombinedOrderException("The batches of {$o->order_no} changed: refresh the list and pick the order again.");
        }
    }

    // ---------------- changing the end product ----------------

    /** Packed items the same mass can become, other than the current one. */
    public function alternatives(object $o)
    {
        $current = DB::table('combined_recipes')->where('code', $o->recipe_code)->value('filled_item');
        return DB::table('combined_recipes')->where('status', 'ok')->where('mass_item', $o->mass_item)
            ->where('packed_item', '<>', $o->item_no)->orderBy('packed_item')->get(['packed_item', 'description', 'filled_item'])
            ->groupBy('packed_item')->map(fn($g) => (object) [
                'item_no' => $g[0]->packed_item, 'description' => $g[0]->description,
                'same_filling' => $g->contains(fn($r) => $r->filled_item === $current),
            ])->values();
    }

    /**
     * Make another product from this order's mass. The original plan gets its batches back, so it still shows as to be
     * made; the order takes over the next pending order of the new product, or goes to BC without a plan if there is none.
     */
    public function convert(int $id, string $newItem, ?string $reason, int $userId, bool $confirmed = false): object
    {
        $order = DB::transaction(function () use ($id, $newItem, $reason, $userId, $confirmed) {
            $o = $this->locked($id);
            if (!in_array($o->status, ['pending', 'stuffed'], true) || (float) $o->output_kg > 0) {
                throw new CombinedOrderException("Batch {$o->batch_no} can no longer be changed: packing has started.");
            }
            $target = $this->alternatives($o)->firstWhere('item_no', $newItem);
            if (!$target) {
                throw new CombinedOrderException("{$newItem} cannot be made from {$o->mass_item}.");
            }
            if ($o->status === 'stuffed' && !$target->same_filling && !$confirmed) {
                throw new CombinedOrderException("{$newItem} uses a different filling (casing) from the one already stuffed. Confirm it was refilled.", true);
            }
            $location = DB::table('combined_recipes')->where('code', $o->recipe_code)->value('location_code');
            $recipe = $this->recipe($newItem, $o->mass_item, $location);

            $codes = DB::table('combined_order_batches')->where('order_id', $id)->pluck('batch_code');
            DB::table('bc_plan_batches')->whereIn('batch_code', $codes)->where('wms_order_no', $o->order_no)
                ->where('wms_status', 'in_progress')->update(['wms_status' => 'pending', 'wms_order_no' => null, 'updated_at' => now()]);
            DB::table('combined_order_batches')->where('order_id', $id)->delete();

            $donor = DB::table('combined_orders AS d')->join('bc_plan_orders AS p', 'p.plan_no', '=', 'd.plan_no')
                ->where('d.status', 'pending')->whereNull('d.converted_at')->where('d.item_no', $newItem)
                ->where('d.mass_item', $o->mass_item)->where('p.status', 'open')
                ->orderBy('d.plan_date')->orderBy('d.batch_seq')->select('d.*')->first();
            if ($donor) {
                $batches = DB::table('combined_order_batches')->where('order_id', $donor->id)->get(['batch_code', 'quantity_base']);
                $this->delete($donor->id);
                $this->attach($id, $batches);
                if ($o->status === 'stuffed') {
                    $this->claim($o);
                }
            }
            DB::table('combined_orders')->where('id', $id)->update([
                'item_no' => $newItem, 'recipe_code' => $recipe->code, 'plan_no' => $donor->plan_no ?? null,
                'converted_at' => now(), 'converted_by' => $userId, 'updated_at' => now(),
                'note' => mb_substr("Changed from {$o->item_no}" . ($reason ? ": {$reason}" : ''), 0, 250),
            ]);
            DB::table('idt_transfers')->whereIn('id', DB::table('combined_order_weighings')->where('order_id', $id)
                ->where('role', 'input')->pluck('idt_transfer_id'))->update(['output_item' => $newItem, 'updated_at' => now()]);
            return $this->preview($id);
        });
        $this->plan();
        return $order;
    }

    // ---------------- station 2: packing (output) ----------------

    /** The stuffed order a transfer to dispatch belongs to. The batch number alone is not unique: the item must match too. */
    public function forDispatch(?string $batchNo, ?string $item, string $status = 'stuffed'): ?object
    {
        if (!self::enabled() || !$batchNo || !$item) {
            return null;
        }
        return DB::table('combined_orders')->where('batch_no', $batchNo)->where('item_no', $item)->where('status', $status)
            ->where('production_date', '>=', today()->subDays(config('combined.match_days'))->toDateString())
            ->orderByDesc('production_date')->first();
    }

    /**
     * Save a transfer to dispatch as output of the order. $transfer holds the idt_transfers columns; the item, batch and
     * transfer_from come from the order. $last closes the order; send it to BC afterwards with send().
     */
    public function recordOutput(int $id, array $transfer, bool $last, ?string $shift, int $userId, bool $confirmed = false): object
    {
        return DB::transaction(function () use ($id, $transfer, $last, $shift, $userId, $confirmed) {
            $o = $this->locked($id);
            $output = (float) $o->output_kg + (float) $transfer['total_weight'];
            if (!$confirmed && $output > (float) $o->input_kg + config('combined.output_tolerance_kg')) {
                throw new CombinedOrderException(sprintf('Output %.2f kg is more than the %.2f kg stuffed. Check the crates, or confirm it is right.',
                    $output, $o->input_kg), true);
            }
            $from = DB::table('combined_recipes')->where('code', $o->recipe_code)->value('packed_from');
            $transferId = DB::table('idt_transfers')->insertGetId([
                'product_code' => $o->item_no, 'batch_no' => $o->batch_no, 'transfer_from' => $from ?: '2055',
                'filter1' => 0, 'user_id' => $userId,
            ] + $transfer);
            return $this->linkOutput($id, $transferId, $last, $shift, $userId);
        });
    }

    /** Book an idt_transfers line already saved (either screen) as output. Call inside the transaction that saved it. */
    public function linkOutput(int $id, int $transferId, bool $last, ?string $shift, int $userId): object
    {
        $o = $this->locked($id);
        if ($o->status !== 'stuffed') {
            throw new CombinedOrderException("Batch {$o->batch_no} is {$o->status}" . ($o->status === 'pending' ? ': it has not been stuffed yet.' : '.'));
        }
        $t = DB::table('idt_transfers')->where('id', $transferId)->lockForUpdate()->first();
        if (!$t || DB::table('combined_order_weighings')->where('idt_transfer_id', $transferId)->where('role', 'output')->exists()) {
            throw new CombinedOrderException('This transfer is missing or already linked to a production order.');
        }
        $kg = (float) $t->total_weight;
        if ($kg <= 0) {
            throw new CombinedOrderException('The weight must be more than zero.');
        }
        if (!in_array((string) $t->location_code, config('combined.dispatch_locations'), true)) {
            throw new CombinedOrderException("Location {$t->location_code} is not a dispatch location.");
        }
        $this->weighing($o, 'output', $transferId, $o->item_no, (string) $t->location_code, $kg, $shift, $userId);
        $link = OrderLinks::find('stuffing_to_packing', 'combined', $id);
        if (!$link) { OrderLinks::create('stuffing_to_packing', 'combined', $id, 'PK-IDT-'.$transferId, [$transferId], $userId); }
        $refs = $link ? array_values(array_unique(array_merge(json_decode($link->forward_refs, true), [$transferId]))) : [$transferId];
        DB::table('station_order_links')->where('stage', 'stuffing_to_packing')->where('source_kind', 'combined')->where('source_id', $id)
            ->update(['forward_refs' => json_encode($refs), 'completed_at' => $last ? now() : null]);
        DB::table('idt_transfers')->where('id', $transferId)->update(['batch_linked' => true, 'updated_at' => now()]);
        $update = ['output_kg' => round((float) $o->output_kg + $kg, 5), 'updated_at' => now()];
        if ($last) {
            $update += ['status' => 'closed', 'closed_at' => now(), 'closed_by' => $userId];
        }
        DB::table('combined_orders')->where('id', $id)->update($update);
        return $this->preview($id);
    }

    // ---------------- order lines ----------------

    /** Rewrite the order's lines from what was weighed; final once the order is closed. */
    private function preview(int $id): object
    {
        $o = DB::table('combined_orders')->where('id', $id)->first();
        $final = $o->status === 'closed';
        $sent = DB::table('generated_production_orders')->where('process', self::PROCESS)->where('production_order_no', $o->order_no)
            ->whereNotNull('transaction_id')->exists();
        if ($sent) {
            throw new CombinedOrderException("Order {$o->order_no} is already final.");
        }
        DB::table('generated_production_orders')->where('process', self::PROCESS)->whereNull('transaction_id')
            ->where(fn($q) => $q->where('production_order_no', $o->order_no)->orWhere('production_order_no', 'like', $o->order_no . '-%'))->delete();
        if ((float) $o->input_kg <= 0) {
            return $o;
        }
        $batches = DB::table('bc_plan_batches')->whereIn('batch_code', DB::table('combined_order_batches')
            ->where('order_id', $id)->pluck('batch_code'))->orderBy('plan_line_no')->orderBy('batch_no')->get();
        // Combined batches (e.g. two 80 kg BC batches made as one 160 kg order) go back to BC as one execution per BC
        // batch, each with its own batch no. and its share of every quantity (by planned kg), so BC completes each of
        // its batches. The shares add up exactly to what was weighed.
        $parts = $batches->isEmpty() ? collect([null]) : $batches->values();
        $planned = $batches->sum(fn($b) => (float) $b->quantity_base);
        $share = fn($b) => $b === null ? 1.0 : ($planned > 0 ? (float) $b->quantity_base / $planned : 1 / $parts->count());
        $documents = $this->documents($o);
        $userId = $o->closed_by ?: DB::table('combined_order_weighings')->where('order_id', $id)->max('user_id');
        $rows = [];
        $given = [];
        $k = 0;
        foreach ($parts as $p => $batch) {
            $last = $p === $parts->count() - 1;
            foreach ($documents as $i => $doc) {
                $no = $o->order_no . ($k ? '-' . ($k + 1) : '');
                $k++;
                $part = function (string $key, float $total) use (&$given, $last, $share, $batch) {
                    $qty = $last ? round($total - ($given[$key] ?? 0), 5) : round($total * $share($batch), 5);
                    $given[$key] = ($given[$key] ?? 0) + $qty;
                    return $qty;
                };
                $common = [
                    'production_order_no' => $no,
                    'plan_order_no' => $final ? $o->plan_no : null,
                    'plan_line_no' => $final && $batch ? $batch->plan_line_no : null,
                    'plan_batch_no' => $final && $batch ? $batch->batch_no : null,
                    'batch_code' => $final && $batch ? $batch->batch_code : null,
                    'batch_completed' => $i === count($documents) - 1 ? 1 : 0,
                    'transaction_id' => $final ? PlanResolver::transactionId('CMB', $no) : null,
                    'routing' => 'Packing-' . ($doc['recipe']->packed_from ?: '2055'),
                    'process' => self::PROCESS, 'recipe' => $doc['recipe']->packing_recipe, 'step' => 1,
                    'external_document_no' => $doc['recipe']->packing_recipe,
                    'weighed_item' => $o->mass_item, 'batch_no' => $o->batch_no, 'net_weight' => $part("{$i}|input", $doc['input']),
                    'user_id' => $userId,
                    'transaction_date' => now()->toDateString(),
                    'published' => 1, // BC gets it through ExecutionPublisher, never the ProductionData export
                    'created_at' => now(), 'updated_at' => now(),
                ];
                foreach ($doc['lines'] as $j => $l) {
                    $l['quantity'] = $part("{$i}|{$j}", (float) $l['quantity']);
                    $rows[] = $common + $l;
                }
            }
        }
        foreach (array_chunk($rows, 50) as $chunk) {
            DB::table('generated_production_orders')->insert($chunk);
        }
        if ($final) {
            DB::table('bc_plan_batches')->where('wms_order_no', $o->order_no)->where('wms_status', 'in_progress')
                ->update(['wms_status' => 'completed', 'updated_at' => now()]);
        }
        return $o;
    }

    /**
     * The order's content: one document per dispatch location, because local (3535) and export (3600) are packed
     * differently. The mass and casings follow the weighed input (shared by output), packaging follows the output.
     */
    private function documents(object $o): array
    {
        // Recipes rebuilt since the order was made: its code may be gone, the product's current recipe then applies.
        $base = DB::table('combined_recipes')->where('code', $o->recipe_code)->where('mass_qty', '>', 0)->first()
            ?: $this->recipe($o->item_no, $o->mass_item);
        if (!$base) {
            throw new CombinedOrderException("There is no combined recipe for {$o->item_no} from {$o->mass_item} any more: check the combined recipes.");
        }
        $input = (float) $o->input_kg;
        $outputs = DB::table('combined_order_weighings')->where('order_id', $o->id)->where('role', 'output')
            ->groupBy('location_code')->orderBy('location_code')->selectRaw('location_code, SUM(kg) AS kg')->pluck('kg', 'location_code')
            ->map(fn($kg) => (float) $kg)->all();
        if (!$outputs) {
            $outputs = [$base->location_code => $input / (float) $base->mass_qty * (float) $base->batch_size]; // expected
        }
        $total = array_sum($outputs);
        $docs = [];
        foreach ($outputs as $location => $kg) {
            $location = (string) $location;
            $recipe = $this->recipe($o->item_no, $o->mass_item, $location) ?: $base;
            $mass = $input * $kg / $total;
            $lines = [['line_no' => 1000, 'line_type' => 'output', 'item_no' => $o->item_no, 'quantity' => round($kg, 5),
                'uom' => $recipe->uom, 'location_code' => $location]];
            $no = 1000;
            foreach (DB::table('combined_recipe_lines')->where('code', $recipe->code)->orderBy('line_no')->get() as $l) {
                $qty = $l->basis === 'output' ? $kg / (float) $recipe->batch_size * (float) $l->qty_per
                    : $mass / (float) $recipe->mass_qty * (float) $l->qty_per;
                if (round($qty, 5) > 0) {
                    $lines[] = ['line_no' => $no += 1000, 'line_type' => 'consumption', 'item_no' => $l->input_item,
                        'quantity' => round($qty, 5), 'uom' => $l->uom, 'location_code' => $l->location_code];
                }
            }
            $docs[] = ['recipe' => $recipe, 'input' => $mass, 'lines' => $lines];
        }
        return $docs;
    }

    // ---------------- BC ----------------

    /**
     * Send a closed order to BC, and ask BC to close the plan when this was its last batch. Call after the transaction
     * that closed it. If BC cannot be reached the order stays queued and bc:push-executions sends it.
     */
    public function send(object $o, ?string $username): string
    {
        $nos = DB::table('generated_production_orders')->where('process', self::PROCESS)->whereNotNull('transaction_id')
            ->where(fn($q) => $q->where('production_order_no', $o->order_no)->orWhere('production_order_no', 'like', $o->order_no . '-%'))
            ->distinct()->pluck('production_order_no')->all();
        try {
            $s = app(ExecutionPublisher::class)->publishNow($nos);
        } catch (\Throwable $e) {
            Log::warning("Combined order {$o->order_no} not sent: " . $e->getMessage());
            return 'Queued for BC; it is sent on the next push.';
        }
        if ($s['rejected']) {
            return 'BC rejected it: ' . DB::table('generated_production_orders')->whereIn('production_order_no', $nos)
                ->where('bc_status', 'rejected')->value('bc_status_message');
        }
        if ($s['staged'] + $s['duplicate'] < count($nos)) {
            return 'Queued for BC; it is sent on the next push.';
        }
        return 'Sent to BC.' . $this->closePlan($o, $username);
    }

    private function closePlan(object $o, ?string $username): string
    {
        if (!$o->plan_no || !config('combined.close_plan_when_done')) {
            return '';
        }
        $open = DB::table('bc_plan_batches')->where('plan_no', $o->plan_no)->whereIn('wms_status', ['pending', 'in_progress'])->exists()
            || DB::table('combined_orders')->where('plan_no', $o->plan_no)->whereIn('status', ['pending', 'stuffed'])->exists();
        if ($open) {
            return '';
        }
        try {
            $r = (new EndOfDay())->close([$o->plan_no], $o->closed_by, $username)[$o->plan_no];
            return $r['ok'] ? " That was the last batch: BC was asked to close {$o->plan_no}." : " {$o->plan_no} was not closed: {$r['message']}";
        } catch (\Throwable $e) {
            return " {$o->plan_no} was not closed: {$e->getMessage()}";
        }
    }
}
