<?php

namespace App\Services\Combined;

use App\Services\BcPlans\PlanProcess;

/** Recipe rows (RecipeData shape) grouped into recipes, with one rule for repeated lines. */
class RecipeBook
{
    /** @var array<string, array<int, object>> recipe key => lines */
    public $recipes = [];

    /** @var array<string, string[]> output item => recipe keys */
    public $byOutput = [];

    public function __construct(iterable $rows)
    {
        foreach ($rows as $r) {
            $r = (object) $r;
            $process = PlanProcess::normalise($r->Process ?? $r->process ?? null);
            if (strcasecmp((string) $process, 'packing') === 0) {
                $process = 'Packing';
            }
            $out = trim((string) $r->output_item);
            $in = trim((string) $r->input_item);
            if (!$process || $out === '' || $in === '') {
                continue;
            }
            $line = (object) [
                'id' => (int) $r->id, 'process' => $process, 'recipe' => trim((string) $r->recipe), 'out' => $out,
                'loc' => trim((string) $r->output_item_location), 'out_desc' => self::text($r->output_item_dec),
                'out_uom' => trim((string) $r->output_item_uom), 'batch' => (float) $r->batch_size, 'in' => $in,
                'desc' => self::text($r->input_item_desc), 'uom' => trim((string) $r->input_item_uom),
                'qty' => (float) $r->input_item_qt_per, 'in_loc' => trim((string) $r->input_item_location),
            ];
            // Packing has one recipe per dispatch location. Before packing the output location is not part of the
            // key: some recipes carry a wrong one on single lines (1230N97), which would split the recipe in two.
            $line->key = implode('|', [$line->process, $line->recipe, $line->out, $process === 'Packing' ? $line->loc : '']);
            $this->recipes[$line->key][] = $line;
        }
        ksort($this->recipes, SORT_STRING);
        foreach ($this->recipes as $key => $lines) {
            $this->byOutput[$lines[0]->out][] = $key;
        }
    }

    /**
     * One line of a recipe per input item. A repeated line counts once and a zero line gives way to a real quantity;
     * two different quantities are reported, not resolved.
     *
     * @return array<string, array{0:object,1:array,2:?string}> item => [line, unused lines, issue]
     */
    public function lines(string $key): array
    {
        $out = [];
        $label = self::label($this->recipes[$key][0]);
        foreach (collect($this->recipes[$key])->groupBy('in') as $item => $group) {
            $group = $group->all();
            $real = array_values(array_filter($group, fn($l) => $l->qty > 0));
            $line = $real[0] ?? $group[0];
            $issue = null;
            if (!$real) {
                $issue = "{$label}: {$item} has no quantity";
            } elseif (count(array_unique(array_map(fn($l) => round($l->qty, 5) . '|' . $l->in_loc . '|' . $l->uom, $real))) > 1) {
                $issue = "{$label}: {$item} is listed with different quantities, units or locations";
            }
            $out[$item] = [$line, array_values(array_filter($group, fn($l) => $l !== $line)), $issue];
        }
        return $out;
    }

    public static function label(object $line): string
    {
        return trim("{$line->process} {$line->recipe}");
    }

    public static function text($v): ?string
    {
        $v = trim((string) $v);
        return $v === '' || strtoupper($v) === 'NULL' ? null : $v;
    }
}
