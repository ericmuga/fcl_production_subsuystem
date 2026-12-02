<?php

namespace App\Console\Commands;

use App\Services\Combined\CombinedWorkbook;
use App\Services\Combined\RecipeCombiner;
use Illuminate\Console\Command;

class CombineRecipes extends Command
{
    protected $signature = 'recipes:combine
        {--excel= : also write the To / From workbook to this file}
        {--dry-run : show the result without changing the combined recipe tables}';

    protected $description = 'Combine the stuffing ... packing recipes into one recipe per packed item (combined_recipes). RecipeData and the draft are only read.';

    public function handle(RecipeCombiner $combiner)
    {
        $recipes = $combiner->fromDatabase();
        if (!$recipes) {
            $this->error('No recipes found in ' . config('combined.source_table') . ': nothing was changed.');
            return 1;
        }
        $this->info(count($recipes) . ' combined recipes from ' . config('combined.source_table') . ': '
            . collect($recipes)->countBy('status')->map(fn($n, $s) => "{$n} {$s}")->implode(', '));
        foreach (collect($recipes)->where('status', 'review') as $r) {
            $this->line("  {$r['code']} ({$r['packed_item']}): {$r['issues']}");
        }
        if (!$this->option('dry-run')) {
            $combiner->store($recipes);
            $this->info('Saved to combined_recipes.');
        }
        if ($path = $this->option('excel')) {
            (new CombinedWorkbook())->save($recipes, $path);
            $this->info("Workbook: {$path}");
        }
        return 0;
    }
}
