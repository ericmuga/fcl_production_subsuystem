<?php

namespace App\Services\BcPlans;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MRP reports in WMS, per item and location (and per due date when $byDay), for plans due in a date range.
 *
 * Execution rate: output planned on the plans (released to WMS) against output posted, both in WMS (batch orders
 * written by the weighing station) and in BC (executed quantity synced back). Firm planned output is shown apart.
 *
 * Material requirements: component demand of the plans (firm planned, released, open, closing), what WMS has consumed,
 * what remains, and from BC: stock and open purchase orders at the location, plus the latest planning / requisition
 * worksheet proposals. BC figures are read live over the bc240 connection; if BC cannot be reached the WMS figures
 * still show and $bcError says why.
 */
class PlanReports
{
    public const EXECUTION_STATUSES = ['released', 'open', 'closing', 'closed'];
    public const REQUIREMENT_STATUSES = ['firm_planned', 'released', 'open', 'closing'];

    public ?string $bcError = null;

    /** Yield report: masses chopped in the range that the stuffing station never weighed (other sections). */
    public array $choppedElsewhere = ['masses' => 0, 'runs' => 0, 'kg' => 0.0];

    /** @return array<int, array> rows */
    public function execution(string $from, string $to, ?string $location = null, ?string $item = null, ?string $section = null, bool $byDay = false): array
    {
        $plans = $this->plans($from, $to, $location, $item, $section)
            ->whereIn('status', array_merge(self::EXECUTION_STATUSES, ['firm_planned']))
            ->get(['plan_no', 'item_no', 'description', 'location_code', 'plan_date', 'uom', 'planned_qty', 'executed_qty', 'status']);
        $posted = $this->postedOutput($plans->pluck('plan_no')->all());

        $rows = [];
        foreach ($plans as $p) {
            $key = $this->key($p->item_no, $p->location_code, $byDay ? substr($p->plan_date, 0, 10) : null);
            $r = &$rows[$key];
            $r = $r ?? [
                'date' => $byDay ? substr($p->plan_date, 0, 10) : null, 'item_no' => $p->item_no, 'description' => $p->description,
                'location_code' => $p->location_code, 'uom' => $p->uom, 'firm_planned' => 0.0, 'planned' => 0.0,
                'posted_wms' => 0.0, 'posted_bc' => 0.0, 'orders' => 0, 'closed' => 0,
            ];
            if ($p->status === 'firm_planned') {
                $r['firm_planned'] += (float) $p->planned_qty;
            } else {
                $r['planned'] += (float) $p->planned_qty;
                $r['posted_wms'] += (float) ($posted[$p->plan_no] ?? 0);
                $r['posted_bc'] += (float) $p->executed_qty;
                $r['orders']++;
                $r['closed'] += $p->status === 'closed' ? 1 : 0;
            }
            unset($r);
        }
        foreach ($rows as &$r) {
            $r['remaining'] = max($r['planned'] - $r['posted_wms'], 0);
            $r['rate_wms'] = $r['planned'] > 0 ? round($r['posted_wms'] / $r['planned'] * 100, 1) : null;
            $r['rate_bc'] = $r['planned'] > 0 ? round($r['posted_bc'] / $r['planned'] * 100, 1) : null;
        }
        unset($r);
        return $this->sorted($rows);
    }

    /** @return array<int, array> rows */
    public function requirements(string $from, string $to, ?string $location = null, ?string $item = null, ?string $section = null, bool $byDay = false): array
    {
        $plans = $this->plans($from, $to, null, null, $section)->whereIn('status', self::REQUIREMENT_STATUSES)
            ->get(['plan_no', 'plan_date', 'status'])->keyBy('plan_no');
        $comps = $plans->isEmpty() ? collect() : DB::table('bc_plan_order_components')
            ->whereIn('plan_no', $plans->keys()->all())->where('is_by_product', 0)
            ->when($location, fn($q) => $q->where('location_code', $location))
            ->when($item, fn($q) => $q->where('item_no', 'like', str_replace('*', '%', $item)))
            ->get(['plan_no', 'item_no', 'description', 'uom', 'location_code', 'expected_qty']);
        $consumed = $this->consumed($plans->keys()->all());

        $rows = [];
        foreach ($comps as $c) {
            $plan = $plans[$c->plan_no];
            $day = $byDay ? substr($plan->plan_date, 0, 10) : null;
            $r = &$rows[$this->key($c->item_no, (string) $c->location_code, $day)];
            $r = $r ?? $this->emptyRequirement($c->item_no, $c->description, (string) $c->location_code, $c->uom, $day);
            $need = (float) $c->expected_qty;
            $used = $plan->status === 'firm_planned' ? 0.0 : min((float) ($consumed[$c->plan_no][$c->item_no] ?? 0), $need);
            // consumption per plan and item is shared over its component lines: count it once
            if ($used > 0) {
                $consumed[$c->plan_no][$c->item_no] -= $used;
            }
            if ($plan->status === 'firm_planned') {
                $r['firm_planned_need'] += $need;
            } else {
                $r['released_need'] += $need;
            }
            $r['consumed'] += $used;
            $r['remaining'] += $need - $used;
            unset($r);
        }

        $this->addBcFigures($rows, $from, $to, $location, $item, $byDay);
        if ($byDay) {
            $this->runningShortage($rows);
        } else {
            foreach ($rows as &$r) {
                $r['shortage'] = max($r['remaining'] - ($r['stock'] ?? 0) - ($r['on_po'] ?? 0), 0);
            }
            unset($r);
        }
        return $this->sorted($rows);
    }

    /** Sections of the yield report (key => label), in production order: each is a hand-over weighed at both ends. */
    public const YIELD_SECTIONS = [
        'chopping' => 'Chopping → stuffing',
        'stuffing' => 'Stuffing → dispatch',
        'combined' => 'Combined orders',
    ];

    /**
     * Yield per section, item and location for work done in the date range: weighed output against weighed input,
     * added up over every batch: the per-batch yield of the harmonize and combined order pages, aggregated.
     *
     *  - chopping  kg chopped (the run's input lines; its output line is that same sum, not weighed) against the kg of
     *              that mass weighed into stuffing. Masses the stuffing station never weighed in the range went to other
     *              sections: they are left out and counted in $choppedElsewhere.
     *  - stuffing  per batch (floor batch + packed item): kg weighed into stuffing against kg on the transfers to
     *              dispatch, beside the recipe yield (what the generated orders expect). A batch with nothing
     *              dispatched yet is waiting and left out of the yield.
     *  - combined  combined orders: weighed input against weighed output; an order not closed yet is waiting.
     *
     * @return array<int, array> rows
     */
    public function yields(string $from, string $to, ?string $location = null, ?string $item = null, ?string $section = null, bool $byDay = false): array
    {
        $entries = [];
        if (!$section || $section === 'chopping') {
            $entries = array_merge($entries, $this->choppingYield($from, $to, $byDay));
        }
        if (!$section || $section === 'stuffing') {
            $entries = array_merge($entries, $this->stuffingYield($from, $to));
        }
        if ((!$section || $section === 'combined') && Schema::hasTable('combined_orders')) {
            $entries = array_merge($entries, $this->combinedYield($from, $to));
        }
        $like = $item ? '/^' . str_replace('\*', '.*', preg_quote($item, '/')) . '$/i' : null;

        $rows = [];
        foreach ($entries as $e) {
            if (($location && $e['location_code'] !== $location) || ($like && !preg_match($like, (string) $e['item_no']))) {
                continue;
            }
            $day = $byDay ? $e['date'] : null;
            $r = &$rows[$e['section'] . '|' . $this->key((string) $e['item_no'], (string) $e['location_code'], $day)];
            $r = $r ?? ['date' => $day, 'section' => self::YIELD_SECTIONS[$e['section']], 'section_key' => $e['section'],
                'item_no' => $e['item_no'], 'description' => null, 'location_code' => $e['location_code'], 'batches' => 0,
                'input_kg' => 0.0, 'measured_in_kg' => 0.0, 'output_kg' => 0.0, 'recipe_kg' => 0.0, 'recipe_in_kg' => 0.0,
                'waiting' => 0, 'waiting_kg' => 0.0, 'low_yield' => null, 'high_yield' => null];
            $r['batches'] += $e['count'];
            $r['input_kg'] += $e['input_kg'];
            if ($e['recipe_kg'] !== null) {
                $r['recipe_kg'] += $e['recipe_kg'];
                $r['recipe_in_kg'] += $e['input_kg'];
            }
            if ($e['output_kg'] > 0) {
                $r['measured_in_kg'] += $e['input_kg'];
                $r['output_kg'] += $e['output_kg'];
                if ($e['per_batch'] && $e['input_kg'] > 0) {
                    $y = round($e['output_kg'] / $e['input_kg'] * 100, 1);
                    $r['low_yield'] = $r['low_yield'] === null ? $y : min($r['low_yield'], $y);
                    $r['high_yield'] = $r['high_yield'] === null ? $y : max($r['high_yield'], $y);
                }
            } else {
                $r['waiting'] += $e['count'];
                $r['waiting_kg'] += $e['input_kg'];
            }
            unset($r);
        }

        // A mass the stuffing station never weighed in the range went to another section: not this hand-over.
        $stuffedMasses = [];
        foreach ($rows as $r) {
            if ($r['section_key'] === 'chopping' && $r['output_kg'] > 0) {
                $stuffedMasses[$r['item_no']] = true;
            }
        }
        $this->choppedElsewhere = ['masses' => 0, 'runs' => 0, 'kg' => 0.0];
        $elsewhere = [];
        foreach ($rows as $k => $r) {
            if ($r['section_key'] === 'chopping' && !isset($stuffedMasses[$r['item_no']])) {
                $elsewhere[$r['item_no']] = true;
                $this->choppedElsewhere['runs'] += $r['batches'];
                $this->choppedElsewhere['kg'] += $r['input_kg'];
                unset($rows[$k]);
            }
        }
        $this->choppedElsewhere['masses'] = count($elsewhere);

        $codes = array_values(array_unique(array_column($rows, 'item_no')));
        $names = [];
        foreach (array_chunk($codes, 1000) as $chunk) {
            $names += DB::table('items')->whereIn('code', $chunk)->pluck('description', 'code')->all();
            // chopping masses are often only in the chopping templates
            $missing = array_values(array_diff($chunk, array_keys($names)));
            if ($missing) {
                $names += DB::table('template_lines')->whereIn('item_code', $missing)->groupBy('item_code')
                    ->select('item_code', DB::raw('MAX(description) AS description'))->pluck('description', 'item_code')->all();
            }
        }
        foreach ($rows as &$r) {
            $r['description'] = $names[$r['item_no']] ?? null;
            self::yieldFigures($r);
        }
        unset($r);

        $rows = array_values($rows);
        $order = array_flip(array_keys(self::YIELD_SECTIONS));
        usort($rows, fn($a, $b) => [$a['date'] ?? '', $order[$a['section_key']], $a['item_no'], $a['location_code']]
            <=> [$b['date'] ?? '', $order[$b['section_key']], $b['item_no'], $b['location_code']]);
        return $rows;
    }

    /** Yield report rows added up per section (the section summary), or into one total row when $all. */
    public static function yieldBySection(array $rows, bool $all = false): array
    {
        $sum = ['batches', 'input_kg', 'measured_in_kg', 'output_kg', 'recipe_kg', 'recipe_in_kg', 'waiting', 'waiting_kg'];
        $out = [];
        foreach ($rows as $r) {
            $k = $all ? 'all' : $r['section_key'];
            $s = &$out[$k];
            $s = $s ?? ['section' => $all ? 'Total' : $r['section'], 'section_key' => $k, 'low_yield' => null, 'high_yield' => null]
                + array_fill_keys($sum, 0.0);
            foreach ($sum as $f) {
                $s[$f] += $r[$f];
            }
            foreach (['low_yield' => 'min', 'high_yield' => 'max'] as $f => $fn) {
                $s[$f] = $r[$f] === null ? $s[$f] : ($s[$f] === null ? $r[$f] : $fn($s[$f], $r[$f]));
            }
            unset($s);
        }
        foreach ($out as &$s) {
            self::yieldFigures($s);
        }
        unset($s);
        return array_values($out);
    }

    /** Yield, recipe yield, variance and loss of a row, from its sums. */
    private static function yieldFigures(array &$r): void
    {
        $r['yield'] = $r['measured_in_kg'] > 0 ? round($r['output_kg'] / $r['measured_in_kg'] * 100, 1) : null;
        $r['recipe_yield'] = $r['recipe_in_kg'] > 0 ? round($r['recipe_kg'] / $r['recipe_in_kg'] * 100, 1) : null;
        $r['variance'] = $r['yield'] !== null && $r['recipe_yield'] !== null ? round($r['yield'] - $r['recipe_yield'], 1) : null;
        $r['loss_kg'] = $r['measured_in_kg'] - $r['output_kg'];
    }

    private static function yieldEntry(string $section, ?string $date, string $item, string $location, int $count, float $in,
        float $out, ?float $recipe, bool $perBatch): array
    {
        return ['section' => $section, 'date' => $date, 'item_no' => $item, 'location_code' => $location, 'count' => $count,
            'input_kg' => $in, 'output_kg' => $out, 'recipe_kg' => $recipe, 'per_batch' => $perBatch];
    }

    /** Stuffing weighings in the range, one per weighing: date, mass item, weight, floor batch, packed item, recipe output. */
    private function stuffingWeighings(string $from, string $to)
    {
        return DB::table('generated_production_orders')
            ->whereBetween('transaction_date', [$from, $to])->whereNotNull('idt_transfer_id')
            ->where('process', '<>', 'Combined')
            ->groupBy('idt_transfer_id')
            ->select('idt_transfer_id', DB::raw('MIN(transaction_date) AS date'), DB::raw('MAX(weighed_item) AS mass'),
                DB::raw('MAX(net_weight) AS kg'), DB::raw('MAX(batch_no) AS batch_no'), DB::raw('MAX(packed_item) AS packed_item'),
                DB::raw("SUM(CASE WHEN line_type = 'output' AND item_no = packed_item THEN quantity ELSE 0 END) AS recipe_out"),
                DB::raw("MAX(CASE WHEN line_type = 'output' AND item_no = packed_item THEN location_code END) AS location_code"))
            ->get();
    }

    /** Chopping → stuffing, per mass (and day): chopped kg against kg of the mass weighed into stuffing. */
    private function choppingYield(string $from, string $to, bool $byDay): array
    {
        $location = (string) (array_search('Chopping', config('bc_plan.process_by_location', []), true) ?: '');
        $day = $byDay ? 'CONVERT(date, created_at)' : "''";
        $chopped = DB::table('chopping_lines')->where('output', 1)
            ->where('created_at', '>=', $from)->where('created_at', '<', date('Y-m-d', strtotime($to . ' +1 day')))
            ->groupBy(array_filter(['item_code', $byDay ? DB::raw($day) : null]))
            ->select('item_code', DB::raw("{$day} AS day"), DB::raw('SUM(weight) AS kg'), DB::raw('COUNT(*) AS runs'))->get();

        $stuffed = [];
        foreach ($this->stuffingWeighings($from, $to) as $w) {
            $k = $w->mass . '|' . ($byDay ? substr($w->date, 0, 10) : '');
            $stuffed[$k] = ($stuffed[$k] ?? 0) + (float) $w->kg;
        }
        if (Schema::hasTable('combined_orders')) {
            DB::table('combined_orders')->whereBetween('production_date', [$from, $to])->where('input_kg', '>', 0)
                ->get(['mass_item', 'production_date', 'input_kg'])
                ->each(function ($o) use (&$stuffed, $byDay) {
                    $k = $o->mass_item . '|' . ($byDay ? substr($o->production_date, 0, 10) : '');
                    $stuffed[$k] = ($stuffed[$k] ?? 0) + (float) $o->input_kg;
                });
        }

        return $chopped->map(function ($c) use ($stuffed, $byDay, $location) {
            $day = $byDay ? substr($c->day, 0, 10) : null;
            return self::yieldEntry('chopping', $day, $c->item_code, $location, (int) $c->runs, (float) $c->kg,
                (float) ($stuffed[$c->item_code . '|' . ($day ?? '')] ?? 0), null, false);
        })->all();
    }

    /** Stuffing → dispatch, per batch (floor batch + packed item): kg stuffed against kg transferred to dispatch. */
    private function stuffingYield(string $from, string $to): array
    {
        $batches = [];
        foreach ($this->stuffingWeighings($from, $to) as $w) {
            if (!$w->batch_no || !$w->packed_item) {
                continue;
            }
            $b = &$batches[$w->batch_no . '|' . $w->packed_item];
            $b = $b ?? ['batch_no' => $w->batch_no, 'item' => $w->packed_item, 'date' => substr($w->date, 0, 10), 'loc' => '', 'in' => 0.0, 'recipe' => 0.0];
            $b['date'] = min($b['date'], substr($w->date, 0, 10));
            $b['loc'] = $b['loc'] ?: (string) $w->location_code;
            $b['in'] += (float) $w->kg;
            $b['recipe'] += (float) $w->recipe_out;
            unset($b);
        }
        // Floor batch numbers come round again every year: only transfers from the start of the range to a week after count.
        $dispatched = [];
        foreach (array_chunk(array_values(array_unique(array_column($batches, 'batch_no'))), 1000) as $chunk) {
            DB::table('idt_transfers')->whereIn('batch_no', $chunk)
                ->where('transfer_from', config('production_orders.harmonize_output_from', '2055'))
                ->where('created_at', '>=', $from)->where('created_at', '<', date('Y-m-d', strtotime($to . ' +8 days')))
                ->groupBy('batch_no', 'product_code')
                ->select('batch_no', 'product_code', DB::raw('SUM(total_weight) AS kg'))->get()
                ->each(function ($t) use (&$dispatched) { $dispatched[$t->batch_no . '|' . $t->product_code] = (float) $t->kg; });
        }

        $out = [];
        foreach ($batches as $k => $b) {
            $out[] = self::yieldEntry('stuffing', $b['date'], $b['item'], $b['loc'], 1, $b['in'], $dispatched[$k] ?? 0.0, $b['recipe'], true);
        }
        // Planned station receipts do not create legacy generated-production rows.
        // Follow their explicit allocation links rather than matching reusable floor
        // batch numbers or using the physical transfer's capture date.
        if (Schema::hasTable('upstream_orders') && Schema::hasTable('packing_plan_transfers')) {
            $packed = DB::table('packing_plan_transfers')->where('incoming_kind', 'local')
                ->groupBy('incoming_id')->select('incoming_id', DB::raw('SUM(quantity_kg) AS kg'));
            $orders = DB::table('upstream_orders AS o')
                ->join('bc_plan_orders AS p', 'p.plan_no', '=', 'o.plan_no')
                ->leftJoinSub($packed, 'packed', fn($join) => $join->on('packed.incoming_id', '=', 'o.id'))
                ->where('o.process', 'Stuffing')->where('o.input_kg', '>', 0)
                ->whereBetween('o.workdate', [$from, $to])
                ->get(['o.workdate', 'o.input_kg', 'p.item_no', 'p.location_code', 'packed.kg']);
            foreach ($orders as $o) {
                $out[] = self::yieldEntry('stuffing', substr($o->workdate, 0, 10), $o->item_no,
                    (string) $o->location_code, 1, (float) $o->input_kg, (float) ($o->kg ?? 0), null, true);
            }
        }
        return $out;
    }

    /** Combined orders made in the range: weighed input against weighed output (closed orders). */
    private function combinedYield(string $from, string $to): array
    {
        return DB::table('combined_orders AS o')->leftJoin('combined_recipes AS r', 'r.code', '=', 'o.recipe_code')
            ->whereBetween('o.production_date', [$from, $to])->where('o.input_kg', '>', 0)
            ->get(['o.item_no', 'o.production_date', 'o.input_kg', 'o.output_kg', 'o.status', 'r.packed_from'])
            ->map(fn($o) => self::yieldEntry('combined', substr($o->production_date, 0, 10), $o->item_no, (string) $o->packed_from, 1,
                (float) $o->input_kg, $o->status === 'closed' ? (float) $o->output_kg : 0.0, null, true))
            ->all();
    }

    /** CSV text of report rows with the given columns (key => header). */
    public static function csv(array $rows, array $columns): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, array_values($columns));
        foreach ($rows as $r) {
            fputcsv($out, array_map(fn($k) => $r[$k] ?? '', array_keys($columns)));
        }
        rewind($out);
        return stream_get_contents($out);
    }

    private function plans(string $from, string $to, ?string $location, ?string $item, ?string $section)
    {
        return DB::table('bc_plan_orders')
            ->whereBetween('plan_date', [$from, $to])
            ->when($location, fn($q) => $q->where('location_code', $location))
            ->when($item, fn($q) => $q->where('item_no', 'like', str_replace('*', '%', $item)))
            ->when($section, fn($q) => $q->where('sections', 'like', '%' . $section . '%'));
    }

    /** Output posted in WMS per plan, attributed to the plan's workdate. */
    private function postedOutput(array $planNos): array
    {
        $out = [];
        foreach (array_chunk($planNos, 1000) as $chunk) {
            $out += DB::table('generated_production_orders')->whereIn('plan_order_no', $chunk)->where('line_type', 'output')
                ->groupBy('plan_order_no')->select('plan_order_no', DB::raw('SUM(quantity) AS qty'))->pluck('qty', 'plan_order_no')->all();
            // Local station captures allocate each IDT's mass across its incoming
            // batches. Combined captures already generate production output above.
            if (Schema::hasTable('packing_plan_transfers')) {
                $captured = DB::table('packing_plan_transfers')->whereIn('plan_no', $chunk)
                    ->where('incoming_kind', 'local')->groupBy('plan_no')
                    ->select('plan_no', DB::raw('SUM(quantity_kg) AS qty'))->pluck('qty', 'plan_no');
                foreach ($captured as $plan => $qty) {
                    $out[$plan] = (float) ($out[$plan] ?? 0) + (float) $qty;
                }
            }
        }
        return $out;
    }

    /** Components consumed in WMS per plan and item (by-products, posted negative, left out). */
    private function consumed(array $planNos): array
    {
        $out = [];
        foreach (array_chunk($planNos, 1000) as $chunk) {
            DB::table('generated_production_orders')->whereIn('plan_order_no', $chunk)->where('line_type', 'consumption')
                ->where('quantity', '>', 0)->groupBy('plan_order_no', 'item_no')
                ->select('plan_order_no', 'item_no', DB::raw('SUM(quantity) AS qty'))->get()
                ->each(function ($r) use (&$out) { $out[$r->plan_order_no][$r->item_no] = (float) $r->qty; });
        }
        return $out;
    }

    /** Stock, open purchase orders and worksheet proposals from BC. Worksheet-only rows are added. */
    private function addBcFigures(array &$rows, string $from, string $to, ?string $location, ?string $item, bool $byDay): void
    {
        try {
            $cfg = config('bc_plan.sql');
            $db = DB::connection($cfg['connection']);
            $t = fn(string $table) => '[' . $cfg['company'] . '$' . $table . '$' . $cfg['base_app_id'] . ']';

            // worksheet proposals (supply) and their component need, per item, location and due date
            $ws = $db->table(DB::raw($t('Requisition Line')))->where('Type', 2)->whereBetween('Due Date', [$from, $to])
                ->when($location, fn($q) => $q->where('Location Code', $location))
                ->when($item, fn($q) => $q->where('No_', 'like', str_replace('*', '%', $item)))
                ->groupBy('No_', 'Location Code', 'Due Date')
                ->select(DB::raw('[No_] AS item_no, [Location Code] AS loc, CONVERT(date, [Due Date]) AS due, SUM([Quantity (Base)]) AS qty, COUNT(*) AS n'))->get();
            foreach ($ws as $w) {
                $r = &$rows[$this->key($w->item_no, $w->loc, $byDay ? substr($w->due, 0, 10) : null)];
                $r = $r ?? $this->emptyRequirement($w->item_no, null, $w->loc, null, $byDay ? substr($w->due, 0, 10) : null);
                $r['ws_supply'] += (float) $w->qty;
                $r['ws_lines'] += (int) $w->n;
                unset($r);
            }
            $pc = $db->table(DB::raw($t('Planning Component')))->whereBetween('Due Date', [$from, $to])
                ->when($location, fn($q) => $q->where('Location Code', $location))
                ->when($item, fn($q) => $q->where('Item No_', 'like', str_replace('*', '%', $item)))
                ->groupBy('Item No_', 'Location Code', 'Due Date')
                ->select(DB::raw('[Item No_] AS item_no, [Location Code] AS loc, CONVERT(date, [Due Date]) AS due, SUM([Expected Quantity (Base)]) AS qty'))->get();
            foreach ($pc as $w) {
                $r = &$rows[$this->key($w->item_no, $w->loc, $byDay ? substr($w->due, 0, 10) : null)];
                $r = $r ?? $this->emptyRequirement($w->item_no, null, $w->loc, null, $byDay ? substr($w->due, 0, 10) : null);
                $r['ws_need'] += (float) $w->qty;
                unset($r);
            }

            // stock and open purchase orders per item and location
            $items = array_values(array_unique(array_column($rows, 'item_no')));
            $stock = $onPo = $info = [];
            foreach (array_chunk($items, 500) as $chunk) {
                $db->table(DB::raw($t('Item Ledger Entry')))->whereIn('Item No_', $chunk)
                    ->groupBy('Item No_', 'Location Code')
                    ->select(DB::raw('[Item No_] AS item_no, [Location Code] AS loc, SUM(Quantity) AS qty'))->get()
                    ->each(function ($s) use (&$stock) { $stock[$s->item_no . '|' . $s->loc] = (float) $s->qty; });
                $db->table(DB::raw($t('Purchase Line')))->where('Document Type', 1)->where('Type', 2)->whereIn('No_', $chunk)
                    ->where('Expected Receipt Date', '<=', $to)
                    ->groupBy('No_', 'Location Code')
                    ->select(DB::raw('[No_] AS item_no, [Location Code] AS loc, SUM([Outstanding Qty_ (Base)]) AS qty'))->get()
                    ->each(function ($s) use (&$onPo) { $onPo[$s->item_no . '|' . $s->loc] = (float) $s->qty; });
                $db->table(DB::raw($t('Item')))->whereIn('No_', $chunk)
                    ->select(DB::raw('[No_] AS item_no, Description AS description, [Base Unit of Measure] AS uom'))->get()
                    ->each(function ($s) use (&$info) { $info[$s->item_no] = $s; });
            }
            foreach ($rows as &$r) {
                $k = $r['item_no'] . '|' . $r['location_code'];
                $r['stock'] = $stock[$k] ?? 0.0;
                $r['on_po'] = $onPo[$k] ?? 0.0;
                if (isset($info[$r['item_no']])) {
                    $r['description'] = $r['description'] ?: $info[$r['item_no']]->description;
                    $r['uom'] = $r['uom'] ?: $info[$r['item_no']]->uom;
                }
            }
            unset($r);
        } catch (\Throwable $e) {
            $this->bcError = 'BC figures (stock, purchase orders, worksheet) could not be read: ' . mb_substr($e->getMessage(), 0, 200);
        }
    }

    /** Per day, stock and purchase orders are used by the earliest days of the same item and location first. */
    private function runningShortage(array &$rows): void
    {
        $keys = array_keys($rows);
        usort($keys, fn($a, $b) => [$rows[$a]['item_no'], $rows[$a]['location_code'], $rows[$a]['date']]
            <=> [$rows[$b]['item_no'], $rows[$b]['location_code'], $rows[$b]['date']]);
        $cover = [];
        foreach ($keys as $k) {
            $r = &$rows[$k];
            $g = $r['item_no'] . '|' . $r['location_code'];
            $cover[$g] = $cover[$g] ?? (($r['stock'] ?? 0) + ($r['on_po'] ?? 0));
            $use = min($cover[$g], $r['remaining']);
            $r['shortage'] = $r['remaining'] - $use;
            $cover[$g] -= $use;
            unset($r);
        }
    }

    private function emptyRequirement(string $itemNo, ?string $description, string $location, ?string $uom, ?string $date): array
    {
        return [
            'date' => $date, 'item_no' => $itemNo, 'description' => $description, 'location_code' => $location, 'uom' => $uom,
            'firm_planned_need' => 0.0, 'released_need' => 0.0, 'consumed' => 0.0, 'remaining' => 0.0,
            'stock' => null, 'on_po' => null, 'shortage' => 0.0, 'ws_supply' => 0.0, 'ws_need' => 0.0, 'ws_lines' => 0,
        ];
    }

    private function key(string $item, string $location, ?string $date): string
    {
        return $item . '|' . $location . '|' . ($date ?? '');
    }

    private function sorted(array $rows): array
    {
        $rows = array_values($rows);
        usort($rows, fn($a, $b) => [$a['date'] ?? '', $a['item_no'], $a['location_code']] <=> [$b['date'] ?? '', $b['item_no'], $b['location_code']]);
        return $rows;
    }
}
