<?php

namespace App\Services\Combined;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Items that end in a packed product: packed items that are not blocked, and everything their recipes use, step by step
 * back to the raw materials. Selections leave out the rest (a mass no packing recipe leads from).
 */
class EndProducts
{
    /** @return array<string, true> item => true */
    public static function items(): array
    {
        $table = config('combined.source_table');
        return Cache::remember('recipe_end_products:' . $table, now()->addHours(10), fn() => self::build(
            new RecipeBook(DB::table($table)->get()), DB::table('items')->where('blocked', 1)->pluck('code')->all()));
    }

    /** @return array<string, true> */
    public static function build(RecipeBook $book, array $blocked): array
    {
        $blocked = array_flip($blocked);
        $found = $queue = [];
        foreach ($book->recipes as $lines) {
            if ($lines[0]->process === 'Packing' && !isset($blocked[$lines[0]->out])) {
                $queue[] = $lines[0]->out;
            }
        }
        while ($queue) {
            $item = array_pop($queue);
            if (isset($found[$item])) {
                continue;
            }
            $found[$item] = true;
            foreach ($book->byOutput[$item] ?? [] as $key) {
                foreach ($book->recipes[$key] as $line) {
                    $queue[] = $line->in;
                }
            }
        }
        return $found;
    }

    /** Keep the rows whose item ends in a packed product. With no recipes to go by, nothing is left out. */
    public static function only($rows, string $column)
    {
        $items = self::items();
        return $items ? $rows->filter(fn($r) => isset($items[$r->$column]))->values() : $rows;
    }

    /** Chopping templates to offer: their output ends in a packed product, or they are on the keep list. */
    public static function templates($templates)
    {
        $items = self::items();
        if (!$items) {
            return $templates;
        }
        $outputs = DB::table('template_lines')->where('type', 'Output')->get(['template_no', 'item_code'])->groupBy('template_no');
        $keep = array_flip(config('combined.keep_templates'));
        return $templates->filter(fn($t) => isset($keep[$t->template_no])
            || ($outputs[$t->template_no] ?? collect())->contains(fn($o) => isset($items[$o->item_code])))->values();
    }
}
