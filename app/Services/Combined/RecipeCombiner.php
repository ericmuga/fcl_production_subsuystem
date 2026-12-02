<?php

namespace App\Services\Combined;

use App\Http\Controllers\SausageController;
use Illuminate\Support\Facades\DB;

/**
 * Folds each packing recipe and the steps before it (stuffing, filling, smoking, ...) into one recipe:
 * stuffing mass + casings + packaging -> packed item. The items in between are no longer made or consumed.
 *
 * factor of a folded step = factor of the line it feeds x that line's quantity / the step's batch size
 * combined quantity       = source quantity x factor
 *
 * build() is pure (rows in, recipes out). Anything that cannot be folded without guessing gets status "review" and is
 * never used for an order.
 */
class RecipeCombiner
{
    private $fold;
    private $triggers;
    private $book;
    private $headers = [];
    private $makers = [];

    public function __construct()
    {
        $this->fold = config('combined.fold_processes');
        $this->triggers = config('combined.trigger_processes');
    }

    /** @return array<int, array> recipes: header fields + lines[] + sources[] */
    public function build(iterable $rows, string $sourceTable): array
    {
        $this->book = new RecipeBook($rows);
        $this->headers = $this->book->recipes;
        $this->makers = [];
        foreach ($this->headers as $key => $lines) {
            if (in_array($lines[0]->process, $this->fold, true)) {
                $this->makers[$lines[0]->out][] = $key;
            }
        }

        $recipes = [];
        $codes = [];
        foreach ($this->headers as $key => $lines) {
            if ($lines[0]->process !== 'Packing') {
                continue;
            }
            foreach ($this->expand($key, 1.0, null, []) as $chain) {
                $processes = array_map(fn($s) => $s->process, $chain['steps']);
                if (!array_intersect($this->triggers, $processes)) {
                    continue;
                }
                $recipe = $this->recipe($lines[0], $chain, $sourceTable);
                $base = mb_substr('CB-' . $recipe['packing_recipe'] . '-' . ($recipe['mass_item'] ?: 'NOMASS'), 0, 50);
                $codes[$base] = ($codes[$base] ?? 0) + 1;
                $recipe['code'] = $codes[$base] === 1 ? $base : $base . '-' . $codes[$base];
                // Not loaded in BC: WMS must not use it either (config/combined_held.php).
                $held = config('combined_held')[$recipe['code']] ?? null;
                if ($held && $recipe['status'] === 'ok') {
                    $recipe['status'] = 'review';
                    $recipe['issues'] = 'Held in BC: ' . $held . ($recipe['issues'] ? '; ' . $recipe['issues'] : '');
                }
                $recipes[] = $recipe;
            }
        }
        return $recipes;
    }

    /**
     * Every way of making this step: one per alternative maker of each input drawn from a folded process.
     *
     * @return array<int, array{steps:array,nodes:array,issues:array}>
     */
    private function expand(string $key, float $factor, ?int $parentId, array $seen): array
    {
        $lines = $this->headers[$key];
        $h = $lines[0];
        $label = RecipeBook::label($h);
        if ($h->batch <= 0) {
            return [['steps' => [$h], 'nodes' => [], 'issues' => ["{$label}: no batch size"]]];
        }
        $issues = count(array_unique(array_map(fn($l) => (string) $l->batch, $lines))) > 1
            ? ["{$label}: lines disagree on the batch size"] : [];

        $chains = [['steps' => [$h], 'nodes' => [], 'issues' => $issues]];
        foreach ($this->book->lines($key) as $item => [$line, $unused, $issue]) {
            $extra = $issue ? [$issue] : [];
            $options = [];
            foreach ($this->makers[$item] ?? [] as $maker) {
                if ($maker === $key || in_array($maker, $seen, true)) {
                    $extra[] = "{$label}: {$item} loops back on itself";
                    continue;
                }
                $m = $this->headers[$maker][0];
                $sub = $m->batch > 0 ? $factor * $line->qty / $m->batch : 0.0;
                foreach ($this->expand($maker, $sub, $line->id, array_merge($seen, [$key])) as $c) {
                    if (strcasecmp($m->out_uom, $line->uom) !== 0) {
                        $c['issues'][] = "{$label}: uses {$item} in {$line->uom} but it is made in {$m->out_uom}";
                    }
                    $options[] = $c;
                }
            }
            $nodes = [['line' => $line, 'factor' => $factor, 'parent' => $parentId, 'used_as' => $options ? 'folded' : 'used']];
            foreach ($unused as $u) {
                $nodes[] = ['line' => $u, 'factor' => $factor, 'parent' => $parentId, 'used_as' => 'duplicate'];
            }
            $options = $options ?: [['steps' => [], 'nodes' => [], 'issues' => []]];
            $next = [];
            foreach ($chains as $chain) {
                foreach ($options as $o) {
                    $next[] = [
                        'steps' => array_merge($chain['steps'], $o['steps']),
                        'nodes' => array_merge($chain['nodes'], $nodes, $o['nodes']),
                        'issues' => array_merge($chain['issues'], $extra, $o['issues']),
                    ];
                }
            }
            $chains = $next;
        }
        return $chains;
    }

    private function recipe(object $p, array $chain, string $sourceTable): array
    {
        $issues = $chain['issues'];
        $notes = $lines = $sources = $seqOf = $mass = [];
        $seq = $lineNo = 0;
        $carried = null;
        foreach ($chain['nodes'] as $n) {
            $l = $n['line'];
            $seqOf[$l->id] = ++$seq;
            $to = null;
            if ($n['used_as'] === 'used') {
                $to = $lineNo += 10000;
                $isMass = in_array($l->process, $this->triggers, true) && strpos($l->in, 'G') === 0;
                if ($isMass) {
                    $mass[] = $l;
                }
                $lines[] = [
                    'line_no' => $to, 'input_item' => $l->in, 'description' => $l->desc, 'uom' => $l->uom,
                    'qty_per' => round($l->qty * $n['factor'], 8), 'location_code' => $l->in_loc, 'process' => $l->process,
                    'basis' => $isMass ? 'mass' : ($l->process === 'Packing' ? 'output' : 'input'),
                ];
            } elseif ($n['used_as'] === 'duplicate') {
                $notes[] = "{$l->process} {$l->recipe}: repeated line for {$l->in} (quantity {$l->qty}, id {$l->id}) not used";
            } elseif ($l->process === 'Packing') {
                $carried = $l;
            }
            $sources[] = [
                'seq' => $seq, 'to_line_no' => $to, 'parent_seq' => $n['parent'] !== null ? ($seqOf[$n['parent']] ?? null) : null,
                'used_as' => $n['used_as'], 'source_id' => $l->id, 'process' => $l->process, 'recipe' => $l->recipe,
                'output_item' => $l->out, 'batch_size' => $l->batch, 'output_location' => $l->loc, 'input_item' => $l->in,
                'description' => $l->desc, 'uom' => $l->uom, 'qty_per' => $l->qty, 'location_code' => $l->in_loc,
                'factor' => round($n['factor'], 10),
            ];
        }

        $m = $mass[0] ?? null;
        $massQty = 0;
        if (count($mass) !== 1) {
            $issues[] = $mass ? 'More than one stuffing mass: ' . implode(', ', array_map(fn($l) => $l->in, $mass))
                : 'No stuffing mass (G item) found';
        }
        if ($m) {
            $massQty = collect($lines)->firstWhere('basis', 'mass')['qty_per'];
            if ($massQty <= 0) {
                $issues[] = "Mass {$m->in} has no quantity";
            }
            if (strcasecmp($m->uom, 'KG') !== 0) {
                $issues[] = "Mass is in {$m->uom}, not KG";
            }
        }
        if (strcasecmp($p->out_uom, 'KG') !== 0) {
            $issues[] = "Output is in {$p->out_uom}, not KG: dispatch records kg";
        }
        $excluded = array_intersect(array_filter([$p->out, $m->in ?? null]), SausageController::ORDER_GENERATION_EXCLUSIONS);
        if ($excluded) {
            $notes[] = 'On the order generation exclusion list: ' . implode(', ', $excluded);
        }
        foreach ($chain['steps'] as $s) {
            if (count(array_unique(array_map(fn($l) => $l->loc, $this->headers[$s->key]))) > 1) {
                $notes[] = trim("{$s->process} {$s->recipe}") . ': lines disagree on the output location';
            }
        }
        $issues = array_values(array_unique($issues));

        return [
            'code' => null, 'packed_item' => $p->out, 'description' => $p->out_desc, 'uom' => $p->out_uom, 'batch_size' => $p->batch,
            'location_code' => $p->loc, 'packed_from' => $carried->in_loc ?? null, 'mass_item' => $m->in ?? null,
            'filled_item' => $m->out ?? null, 'mass_qty' => $massQty, 'packing_recipe' => $p->recipe,
            'steps' => mb_substr(implode(' > ', array_map(fn($s) => trim("{$s->process} {$s->recipe}"), array_reverse($chain['steps']))), 0, 255),
            'status' => $issues ? 'review' : ($excluded ? 'excluded' : 'ok'),
            'issues' => implode('; ', array_merge($issues, array_unique($notes))) ?: null,
            'source_table' => $sourceTable, 'lines' => $lines, 'sources' => $sources,
        ];
    }

    /** Build from the configured recipe table. */
    public function fromDatabase(): array
    {
        $table = config('combined.source_table');
        return self::describe($this->build(DB::table($table)->orderBy('id')->get(), $table),
            DB::table('items')->pluck('description', 'code')->all());
    }

    /** Fill blank product names from the item list. */
    public static function describe(array $recipes, array $names): array
    {
        foreach ($recipes as &$r) {
            $r['description'] = $r['description'] ?: ($names[$r['packed_item']] ?? null);
        }
        return $recipes;
    }

    /** Replace the combined recipe tables. Orders already made keep their recipe code. */
    public function store(array $recipes): void
    {
        $now = now();
        $stamp = ['created_at' => $now, 'updated_at' => $now];
        $heads = $lines = $sources = [];
        foreach ($recipes as $r) {
            foreach ($r['lines'] as $l) {
                $lines[] = ['code' => $r['code']] + $l + $stamp;
            }
            foreach ($r['sources'] as $s) {
                $sources[] = ['code' => $r['code']] + $s + $stamp;
            }
            unset($r['lines'], $r['sources']);
            $heads[] = $r + $stamp;
        }
        DB::transaction(function () use ($heads, $lines, $sources) {
            foreach (['combined_recipes' => $heads, 'combined_recipe_lines' => $lines, 'combined_recipe_sources' => $sources] as $table => $rows) {
                DB::table($table)->delete();
                foreach (array_chunk($rows, 80) as $chunk) { // SQL Server: at most 2,100 parameters per statement
                    DB::table($table)->insert($chunk);
                }
            }
        });
    }
}
