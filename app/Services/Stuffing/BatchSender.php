<?php

namespace App\Services\Stuffing;

use App\Services\BcPlans\BcStaging;
use App\Services\BcPlans\PlanResolver;
use App\Services\Combined\CombinedOrders;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stuffing weighings sent to BC per batch, on request.
 *
 * The floor batch number (30L14) is the same for every product made that day and comes round again every year, so each
 * weighing gets a batch ID: year, floor batch and packed product (26-30L14-J1230E05). All weighings of a batch ID are
 * added up into one production order per step (and BC plan). Sending makes a send ID (SB261202-7) that marks every
 * order and weighing sent with it; the orders go to BC staging, where BC's job creates and posts them.
 */
class BatchSender
{
    private const MONTHS = 'ABCDEFGHJKLM';   // the floor's month letters: no I
    private static $installed;
    private $staging;

    public function __construct(?BcStaging $staging = null)
    {
        $this->staging = $staging;
    }

    private function staging(): BcStaging
    {
        return $this->staging = $this->staging ?? new BcStaging();
    }

    /** True once the migration has run (the code can be deployed first). */
    public static function installed(): bool
    {
        return self::$installed = self::$installed ?? Schema::hasColumn('generated_production_orders', 'aggregated_order_no');
    }

    /** Stuffing orders wait for Send stuffing to BC instead of going one weighing at a time. */
    public static function holds(): bool
    {
        return (bool) config('production_orders.aggregate') && self::installed();
    }

    /** Unique batch ID of a weighing: 26-30L14-J1230E05, or 261202-<batch>-<product> when the batch has no day prefix. */
    public static function batchId(string $batchNo, string $packedItem, string $date): string
    {
        $batchNo = strtoupper(trim($batchNo));
        $year = (int) substr($date, 0, 4);
        if (preg_match('/^(\d{2})([A-HJ-M])/', $batchNo, $m)) {
            // A December batch weighed in January belongs to the year before.
            if (strpos(self::MONTHS, $m[2]) + 1 - (int) substr($date, 5, 2) > 6) {
                $year--;
            }
            return sprintf('%02d-%s-%s', $year % 100, $batchNo, $packedItem);
        }
        return date('ymd', strtotime($date)) . "-{$batchNo}-{$packedItem}";
    }

    /** Lines of stuffing weighings not yet sent anywhere, between the dates. */
    private function openLines(string $from, string $to): Collection
    {
        return DB::table('generated_production_orders')->whereBetween('transaction_date', [$from, $to])
            ->whereNotNull('idt_transfer_id')->whereNotNull('packed_item')->whereNotNull('batch_no')->where('batch_no', '<>', '')
            ->where(fn($q) => $q->whereNull('process')->orWhere('process', '<>', CombinedOrders::PROCESS))
            ->whereNull('production_data_at')->whereNull('bc_staged_at')->whereNull('released_at')->where('published', 0)
            ->whereNull('aggregated_order_no')
            ->orderBy('idt_transfer_id')->orderBy('step')->orderBy('line_no')
            ->get(['id', 'production_order_no', 'line_no', 'line_type', 'item_no', 'quantity', 'uom', 'location_code', 'bin_code', 'routing',
                'process', 'recipe', 'external_document_no', 'step', 'idt_transfer_id', 'packed_item', 'batch_no', 'net_weight', 'plan_order_no',
                'transaction_date', 'created_at', 'batch_code', 'batch_completed', 'batch_uid'])
            ->each(fn($l) => $l->uid = $l->batch_uid ?: self::batchId($l->batch_no, $l->packed_item, (string) $l->transaction_date));
    }

    /**
     * Open batches with what sending them would make.
     *
     * @return Collection<int, object{uid:string,batch_no:string,packed_item:string,first_date:string,weighings:int,stuffed_kg:float,packed_kg:float,plans:array,orders:array}>
     */
    public function batches(string $from, string $to, ?string $search = null): Collection
    {
        $names = null;
        return $this->openLines($from, $to)->groupBy('uid')
            ->filter(fn($lines, $uid) => !$search || stripos($uid, $search) !== false)
            ->map(function ($lines, $uid) use (&$names) {
                $first = $lines->first();
                $orders = $this->aggregate($lines);
                $names = $names ?? DB::table('items')->pluck('description', 'code');
                return (object) [
                    'uid' => $uid, 'batch_no' => $first->batch_no, 'packed_item' => $first->packed_item,
                    'description' => $names[$first->packed_item] ?? null,
                    'first_date' => (string) $lines->min('transaction_date'),
                    'weighings' => $lines->pluck('idt_transfer_id')->unique()->count(),
                    'stuffed_kg' => round((float) $lines->groupBy('idt_transfer_id')->sum(fn($w) => (float) $w->first()->net_weight), 3),
                    'packed_kg' => round((float) $lines->where('line_type', 'output')->filter(fn($l) => $l->item_no === $l->packed_item)->sum('quantity'), 3),
                    'plans' => collect($orders)->pluck('plan_order_no')->filter()->unique()->values()->all(),
                    'orders' => $orders,
                ];
            })->sortBy([['first_date', 'desc'], ['uid', 'asc']])->values();
    }

    /**
     * One order per step and plan, every weighing's lines of that step added up (same item, unit, location and bin).
     */
    public function aggregate(Collection $lines): array
    {
        $groups = [];
        foreach ($lines->groupBy('production_order_no') as $orderNo => $order) {
            $out = $order->firstWhere('line_type', 'output');
            if (!$out) {
                continue;   // an order without its output line is not sent
            }
            $key = implode('|', [$out->step, $out->plan_order_no, $out->item_no, $out->routing, $out->location_code]);
            $g = &$groups[$key];
            $g = $g ?? ['step' => (int) $out->step, 'process' => $out->process, 'routing' => $out->routing, 'recipe' => $out->recipe,
                'external_document_no' => $out->external_document_no, 'plan_order_no' => $out->plan_order_no, 'item_no' => $out->item_no,
                'uom' => $out->uom, 'location_code' => $out->location_code, 'bin_code' => $out->bin_code, 'quantity' => 0.0,
                'transaction_date' => (string) $out->transaction_date, 'last_at' => (string) $out->created_at,
                'source_orders' => [], 'weighings' => [], 'line_ids' => [], 'batch_codes' => [], 'lines' => []];
            $g['source_orders'][] = $orderNo;
            $g['transaction_date'] = max($g['transaction_date'], (string) $out->transaction_date);
            $g['last_at'] = max($g['last_at'], (string) $out->created_at);
            foreach ($order as $l) {
                $g['weighings'][$l->idt_transfer_id] = true;
                $g['line_ids'][] = $l->id;
                if ($l->batch_code && $l->batch_completed) {
                    $g['batch_codes'][$l->batch_code] = true;
                }
                $lk = implode('|', [$l->line_type, $l->item_no, $l->uom, $l->location_code, $l->bin_code]);
                $g['lines'][$lk] = $g['lines'][$lk] ?? ['line_type' => $l->line_type, 'item_no' => $l->item_no, 'uom' => $l->uom,
                    'location_code' => $l->location_code, 'bin_code' => $l->bin_code, 'quantity' => 0.0];
                $g['lines'][$lk]['quantity'] += (float) $l->quantity;
                if ($l->line_type === 'output' && $l->id === $out->id) {
                    $g['quantity'] += (float) $l->quantity;
                }
            }
            unset($g);
        }
        foreach ($groups as &$g) {
            // Output first as line 1000, then the consumption 2000, 3000... as the generated orders.
            $lines = collect($g['lines'])->sortBy(fn($l) => $l['line_type'] === 'output' ? 0 : 1)->values();
            $g['lines'] = $lines->map(fn($l, $i) => ['line_no' => ($i + 1) * 1000, 'quantity' => round($l['quantity'], 5)] + $l)->all();
            $g['quantity'] = round($g['quantity'], 5);
            $g['weighings'] = count($g['weighings']);
            $g['batch_codes'] = array_keys($g['batch_codes']);
        }
        unset($g);
        return collect($groups)->sortBy('step')->values()->all();
    }

    /**
     * Send these batch IDs to BC under one new send ID.
     *
     * @return array{send_id:?string,batches:int,orders:int,staged:int,duplicate:int,rejected:int,errors:int,messages:string[]}
     */
    public function send(array $uids, string $from, string $to, ?string $username, ?int $userId): array
    {
        $stats = ['send_id' => null, 'batches' => 0, 'orders' => 0, 'staged' => 0, 'duplicate' => 0, 'rejected' => 0, 'errors' => 0, 'messages' => []];
        $uids = array_values(array_unique(array_filter($uids)));
        if (!$uids) {
            return $stats;
        }

        // Claim the lines first (marked with the send ID), so a second click or another PC cannot send them again.
        $ids = DB::transaction(function () use ($uids, $from, $to, $username, $userId, &$stats) {
            $lines = $this->openLines($from, $to)->whereIn('uid', $uids);
            if ($lines->isEmpty()) {
                return [];
            }
            $locked = DB::table('generated_production_orders')->whereIn('id', $lines->pluck('id')->all())->lockForUpdate()
                ->whereNull('aggregated_order_no')->whereNull('released_at')->whereNull('bc_staged_at')->where('published', 0)->pluck('id')->flip();
            $lines = $lines->filter(fn($l) => isset($locked[$l->id]));
            if ($lines->isEmpty()) {
                return [];
            }
            $now = now();
            $batchId = DB::table('bc_send_batches')->insertGetId(['sent_by' => $username, 'user_id' => $userId, 'created_at' => $now, 'updated_at' => $now]);
            $sendId = 'SB' . $now->format('ymd') . '-' . $batchId;
            $stats['send_id'] = $sendId;
            $ids = [];
            foreach ($lines->groupBy('uid') as $uid => $batch) {
                $stats['batches']++;
                $first = $batch->first();
                foreach ($this->aggregate($batch) as $o) {
                    $id = DB::table('aggregated_production_orders')->insertGetId([
                        'send_id' => $sendId, 'batch_uid' => $uid, 'batch_no' => $first->batch_no, 'packed_item' => $first->packed_item,
                        'step' => $o['step'], 'process' => $o['process'], 'routing' => $o['routing'], 'recipe' => $o['recipe'],
                        'external_document_no' => $o['external_document_no'], 'plan_order_no' => $o['plan_order_no'], 'item_no' => $o['item_no'],
                        'quantity' => $o['quantity'], 'uom' => $o['uom'], 'location_code' => $o['location_code'], 'bin_code' => $o['bin_code'],
                        'transaction_date' => $o['transaction_date'], 'weighings' => $o['weighings'],
                        'source_orders' => implode(',', $o['source_orders']), 'bc_status' => 'sending', 'created_at' => $o['last_at'], 'updated_at' => $now,
                    ]);
                    // P20_3_1420105 -> P20_3_A15: the same routing prefix and series, A for aggregated.
                    $orderNo = preg_replace('/_[^_]*$/', '', $o['source_orders'][0]) . '_A' . $id;
                    DB::table('aggregated_production_orders')->where('id', $id)->update([
                        'production_order_no' => $orderNo, 'transaction_id' => PlanResolver::transactionId('AGG', $sendId . ':' . $orderNo)]);
                    DB::table('aggregated_production_order_lines')->insert(array_map(fn($l) => ['aggregated_order_id' => $id,
                        'line_no' => $l['line_no'], 'line_type' => $l['line_type'], 'item_no' => $l['item_no'], 'quantity' => $l['quantity'],
                        'uom' => $l['uom'], 'location_code' => $l['location_code'], 'bin_code' => $l['bin_code']], $o['lines']));
                    foreach (array_chunk($o['line_ids'], 500) as $chunk) {
                        DB::table('generated_production_orders')->whereIn('id', $chunk)->update(['batch_uid' => $uid, 'aggregated_order_no' => $orderNo,
                            'send_id' => $sendId, 'released_at' => $now, 'released_to' => 'aggregate', 'published' => 1, 'updated_at' => $now]);
                    }
                    $ids[$id] = $o['batch_codes'];
                    $stats['orders']++;
                }
            }
            DB::table('bc_send_batches')->where('id', $batchId)->update(['send_id' => $sendId, 'batches' => $stats['batches'], 'orders' => $stats['orders']]);
            return $ids;
        });

        foreach ($ids as $id => $batchCodes) {
            $this->stage($id, $username, $batchCodes, $stats);
        }
        if ($stats['send_id']) {
            DB::table('bc_send_batches')->where('send_id', $stats['send_id'])->update(['staged' => $stats['staged'] + $stats['duplicate'],
                'rejected' => $stats['rejected'], 'errors' => $stats['errors'], 'updated_at' => now()]);
        }
        return $stats;
    }

    /** Send again the orders BC could not be reached for (BC accepts a transaction ID once, so this is safe). */
    public function retry(?string $username): array
    {
        $stats = ['staged' => 0, 'duplicate' => 0, 'rejected' => 0, 'errors' => 0, 'messages' => []];
        foreach (DB::table('aggregated_production_orders')->whereIn('bc_status', ['sending', 'error'])->whereNull('bc_staged_at')->pluck('id') as $id) {
            $this->stage($id, $username, null, $stats);
        }
        return $stats;
    }

    private function stage(int $id, ?string $username, ?array $batchCodes, array &$stats): void
    {
        $o = DB::table('aggregated_production_orders')->find($id);
        $lines = DB::table('aggregated_production_order_lines')->where('aggregated_order_id', $id)->orderBy('line_no')->get();
        $utc = now()->parse($o->created_at)->subHours((int) config('bc_plan.utc_offset_hours', 3))->format('Y-m-d H:i:s');
        $header = [
            'production_order_no' => $o->production_order_no, 'transaction_id' => $o->transaction_id, 'plan_order_no' => $o->plan_order_no,
            // Several BC batches can be in one aggregated order: BC nets it against the plan.
            'plan_line_no' => null, 'plan_batch_no' => null, 'batch_completed' => true,
            'item_no' => $o->item_no, 'quantity' => (float) $o->quantity, 'uom' => $o->uom, 'location_code' => $o->location_code,
            'bin_code' => $o->bin_code, 'user' => $username, 'routing' => $o->routing, 'date_time' => $utc,
            'transaction_date' => $o->transaction_date, 'external_document_no' => $o->external_document_no,
        ];
        $rows = $lines->map(fn($l) => ['line_no' => (int) $l->line_no, 'item_no' => $l->item_no, 'quantity' => (float) $l->quantity,
            'uom' => $l->uom, 'location_code' => $l->location_code, 'bin_code' => $l->bin_code, 'entry_type' => $l->line_type,
            'date_time' => $utc, 'user' => $username, 'batch_no' => $o->batch_uid])->all();
        try {
            $res = $this->staging()->stageExecutionOrder($header, $rows);
            $stats[$res['result']]++;
            $status = $res['result'] === 'rejected' ? 'rejected' : 'pending';
            $this->mark($o, $status, $res['message'], true);
            if ($status === 'pending') {
                $codes = $batchCodes ?? DB::table('generated_production_orders')->where('aggregated_order_no', $o->production_order_no)
                    ->where('batch_completed', 1)->whereNotNull('batch_code')->distinct()->pluck('batch_code')->all();
                foreach ($codes as $code) {
                    PlanResolver::completeBatch($code);
                }
            } else {
                $stats['messages'][] = "{$o->production_order_no}: {$res['message']}";
            }
        } catch (\Throwable $e) {
            $stats['errors']++;
            $stats['messages'][] = "{$o->production_order_no}: " . mb_substr($e->getMessage(), 0, 200);
            $this->mark($o, 'error', mb_substr($e->getMessage(), 0, 250), false);
        }
    }

    private function mark(object $o, string $status, string $message, bool $staged): void
    {
        $values = ['bc_status' => $status, 'bc_status_message' => mb_substr($message, 0, 250), 'updated_at' => now()];
        DB::table('aggregated_production_orders')->where('id', $o->id)->update($values + ($staged ? ['bc_staged_at' => now()] : []));
        DB::table('generated_production_orders')->where('aggregated_order_no', $o->production_order_no)->update($values);
    }

    /** Read BC's status back for orders BC has not finished. */
    public function refreshStatuses(): int
    {
        $open = DB::table('aggregated_production_orders')->whereNotNull('bc_staged_at')
            ->whereNotIn('bc_status', ['completed', 'processed', 'rejected'])->get();
        if ($open->isEmpty()) {
            return 0;
        }
        $statuses = $this->staging()->statuses($open->pluck('transaction_id')->all());
        $n = 0;
        foreach ($open as $o) {
            if ($s = $statuses[$o->transaction_id] ?? null) {
                $this->mark($o, $s['status'], (string) $s['message'], false);
                DB::table('aggregated_production_orders')->where('id', $o->id)->update(['finished_order_no' => $s['finished_order_no'] ?: null]);
                $n++;
            }
        }
        return $n;
    }
}
