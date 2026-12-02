<?php

namespace App\Services\Combined;

use Illuminate\Support\Facades\DB;

/**
 * Demand per section for a day, from the BC plans of packed items (J, K): each plan is broken down through the recipes
 * (packing, stuffing, smoking, chopping, mincing, spice premixes) to butchery meat and dry materials (H items).
 *
 * Plans of the items in between (stuffed items, masses) are not added: they are the same demand again. Nothing is netted
 * against stock. Sections follow one another, so a kg of sausage counts once in each section it passes.
 */
class Demand
{
    private $book;
    private $memo = [];
    public $warnings = [];

    public function __construct(?RecipeBook $book = null)
    {
        $this->book = $book ?? new RecipeBook(DB::table(config('combined.source_table'))->orderBy('id')->get());
    }

    /**
     * @return array<int, array{section:string,item:string,description:?string,uom:string,location:string,qty:float,for:array<string,float>}>
     */
    public function plan(string $date): array
    {
        $plans = DB::table('bc_plan_orders')->whereIn('status', config('combined.demand_statuses'))->where('plan_date', $date)
            ->where(fn($q) => $q->where('item_no', 'like', 'J%')->orWhere('item_no', 'like', 'K%'))
            ->where('planned_qty', '>', 0)->get();
        $rows = [];
        foreach ($plans as $p) {
            $start = $this->maker($p->item_no, (string) ($p->bc_location_code ?: $p->location_code), true);
            if (!$start) {
                $this->warn("{$p->plan_no}: {$p->item_no} has no packing recipe, so nothing below packing is counted for it");
                $this->add($rows, ['section' => 'Packing', 'item' => $p->item_no, 'description' => $p->description, 'uom' => $p->uom ?: 'KG',
                    'location' => (string) $p->location_code], (float) $p->planned_qty, $p->item_no);
                continue;
            }
            foreach ($this->unit($start, []) as $r) {
                $this->add($rows, $r, $r['qty'] * (float) $p->planned_qty, $p->item_no);
            }
        }
        $names = DB::table('items')->pluck('description', 'code');
        foreach ($rows as &$r) {
            $r['description'] = $r['description'] ?: ($names[$r['item']] ?? null);
            $r['qty'] = round($r['qty'], 3);
            arsort($r['for']);
        }
        unset($r);
        $order = array_flip(config('combined.sections'));
        usort($rows, fn($a, $b) => [$order[$a['section']] ?? 99, -$a['qty']] <=> [$order[$b['section']] ?? 99, -$b['qty']]);
        return $rows;
    }

    private function add(array &$rows, array $r, float $qty, string $for): void
    {
        $key = implode('|', [$r['section'], $r['item'], $r['uom'], $r['location']]);
        $rows[$key] = $rows[$key] ?? ['qty' => 0.0, 'for' => []] + $r;
        $rows[$key]['qty'] += $qty;
        $rows[$key]['for'][$for] = ($rows[$key]['for'][$for] ?? 0) + $qty;
    }

    private function warn(string $message): void
    {
        $this->warnings[$message] = $message;
    }

    /** The recipe that makes an item: the one for this location first, then the first by process and code. */
    private function maker(string $item, string $location, bool $packing = false): ?string
    {
        $keys = array_values(array_filter($this->book->byOutput[$item] ?? [], function ($k) use ($packing) {
            $h = $this->book->recipes[$k][0];
            return $h->batch > 0 && (!$packing || $h->process === 'Packing');
        }));
        if (!$keys) {
            return null;
        }
        $here = array_values(array_filter($keys, fn($k) => $this->book->recipes[$k][0]->loc === $location));
        $best = $here ?: $keys;
        if (count($best) > 1) {
            $this->warn("{$item} has several recipes (" . implode(', ', array_map(fn($k) => RecipeBook::label($this->book->recipes[$k][0]), $best))
                . '): the first is used');
        }
        return $best[0];
    }

    public static function section(string $process): string
    {
        return config('combined.section_by_process')[$process] ?? config('combined.section_default');
    }

    /**
     * Inputs that replace one another. Mincing recipes list every cut that can be used, each at the whole quantity
     * (G2009: 20 cuts at 99.5 per 100): adding them up would ask for 20 times the meat.
     *
     * @return array<string, object> item => line; empty when the inputs are all needed
     */
    private function alternatives(object $h, array $lines): array
    {
        $full = [];
        foreach ($lines as $item => [$l]) {
            if (strpos((string) $item, 'G') === 0 && strcasecmp($l->uom, $h->out_uom) === 0 && $l->qty >= 0.9 * $h->batch
                && !in_array($item, config('combined.utility_items'), true)) {
                $full[$item] = $l;
            }
        }
        return count($full) > 1 ? $full : [];
    }

    /** Everything needed for one unit of a recipe's output, the output itself included. */
    private function unit(string $key, array $path): array
    {
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        $h = $this->book->recipes[$key][0];
        $section = self::section($h->process);
        $rows = [];
        // Stuffing is measured by the mass that goes in, not by the stuffed item that comes out.
        if ($section !== 'Stuffing') {
            $this->add($rows, ['section' => $section, 'item' => $h->out, 'description' => $h->out_desc, 'uom' => $h->out_uom,
                'location' => $h->loc], 1.0, '');
        }
        $looped = false;
        $lines = $this->book->lines($key);
        $choice = $this->alternatives($h, $lines);
        if ($choice) {
            $meat = array_filter($choice, fn($l) => in_array($l->in_loc, config('combined.butchery_locations'), true));
            if ($meat) {
                // Butchery decides which cut: the demand is for the minced item, with the cuts it can be made from.
                $this->add($rows, ['section' => 'Butchery', 'item' => $h->out, 'uom' => 'KG', 'location' => reset($meat)->in_loc,
                    'description' => "Meat for {$h->out}: any of " . implode(', ', array_map(fn($l) => $l->in, $choice))],
                    max(array_map(fn($l) => $l->qty, $choice)) / $h->batch, '');
                $lines = array_diff_key($lines, $choice);
            } else {
                $this->warn(RecipeBook::label($h) . ': any of ' . implode(', ', array_keys($choice)) . ' makes ' . $h->out . ': the first is used');
                $lines = array_diff_key($lines, array_slice($choice, 1, null, true));
            }
        }
        foreach ($lines as $item => [$l, , $issue]) {
            if ($issue && $l->qty > 0) {
                $this->warn($issue . ': the first is used');
            }
            $qty = $l->qty / $h->batch;
            if ($qty <= 0 || in_array($item, config('combined.utility_items'), true)) {
                continue;
            }
            $row = ['item' => (string) $item, 'description' => $l->desc, 'uom' => $l->uom, 'location' => $l->in_loc];
            if (strpos((string) $item, 'H') === 0) {
                $this->add($rows, ['section' => 'Dry materials'] + $row, $qty, '');
                continue;
            }
            if (in_array($l->in_loc, config('combined.butchery_locations'), true)) {
                $this->add($rows, ['section' => 'Butchery'] + $row, $qty, '');
                continue;
            }
            if ($section === 'Stuffing') {
                $this->add($rows, ['section' => 'Stuffing'] + $row, $qty, '');
            }
            $maker = $this->maker((string) $item, $l->in_loc);
            if ($maker === null) {
                $this->warn("{$item} " . ($l->desc ?: '') . " ({$l->in_loc}) has no recipe: it is not broken down");
                continue;
            }
            if ($maker === $key || in_array($maker, $path, true)) {
                $looped = true;
                $this->warn(RecipeBook::label($l) . ": {$item} loops back on itself and is not broken down");
                continue;
            }
            if (strcasecmp($this->book->recipes[$maker][0]->out_uom, $l->uom) !== 0) {
                $this->warn(RecipeBook::label($l) . ": uses {$item} in {$l->uom} but it is made in {$this->book->recipes[$maker][0]->out_uom}; it is not broken down");
                continue;
            }
            foreach ($this->unit($maker, array_merge($path, [$key])) as $r) {
                $this->add($rows, $r, $r['qty'] * $qty, '');
            }
        }
        $rows = array_values($rows);
        if (!$looped) {
            $this->memo[$key] = $rows;
        }
        return $rows;
    }

    /** Mass to chop on a day: item => kg. */
    public function masses(string $date): array
    {
        $out = [];
        foreach ($this->plan($date) as $r) {
            if ($r['section'] === 'Chopping') {
                $out[$r['item']] = ($out[$r['item']] ?? 0) + $r['qty'];
            }
        }
        return $out;
    }

    /** Recipe code and output per batch of the chopping recipe used for a mass. */
    public function chopping(string $mass): ?object
    {
        $key = $this->maker($mass, '2055');
        return $key ? $this->book->recipes[$key][0] : null;
    }

    /**
     * What was done on a day in the sections that capture it: packing (transfers to dispatch), stuffing (mass weighed)
     * and chopping (closed runs). The other sections are not captured against the plan yet.
     *
     * @return array<string, array<string, float>> section => item => kg
     */
    public function fulfilment(string $date, array $plan): array
    {
        $items = fn($section) => collect($plan)->where('section', $section)->pluck('item')->unique()->values()->all();
        $next = date('Y-m-d', strtotime($date . ' +1 day'));
        $transfers = function (array $codes) use ($date, $next) {
            return DB::table('idt_transfers')->whereIn('product_code', $codes ?: [''])
                ->where('created_at', '>=', $date)->where('created_at', '<', $next)->groupBy('product_code');
        };
        $kg = fn($query) => $query->selectRaw('product_code AS item, SUM(total_weight) AS kg')->pluck('kg', 'item')->map(fn($v) => (float) $v)->all();
        return [
            'Packing' => $kg($transfers($items('Packing'))->whereIn('location_code', config('combined.dispatch_locations'))),
            'Stuffing' => $kg($transfers($items('Stuffing'))->whereNotNull('output_item')->where('output_item', '<>', '')),
            'Chopping' => DB::table('chopping_plan_runs')->where('plan_date', $date)->where('status', 'done')
                ->groupBy('mass_item')->selectRaw('mass_item AS item, SUM(actual_kg) AS kg')->pluck('kg', 'item')->map(fn($v) => (float) $v)->all(),
        ];
    }
}
