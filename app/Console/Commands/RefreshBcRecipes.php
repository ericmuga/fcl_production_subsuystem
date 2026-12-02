<?php

namespace App\Console\Commands;

use App\Services\BcRecipes\BcRecipeCopy;
use Illuminate\Console\Command;

/** Same as Refresh on Recipes in BC, for a scheduled task. Only reads BC. */
class RefreshBcRecipes extends Command
{
    protected $signature = 'bc:refresh-recipes';

    protected $description = 'Copy the recipes (production BOMs) BC uses into WMS (read-only copy)';

    public function handle()
    {
        try {
            $r = (new BcRecipeCopy())->refresh('bc:refresh-recipes');
        } catch (\Throwable $e) {
            $this->error('Refresh failed, so the copy was not changed: ' . $e->getMessage());
            return 1;
        }
        $this->info("Copied {$r['recipes']} recipes ({$r['boms']} BOMs, {$r['lines']} lines) from {$r['source']} in {$r['seconds']} s.");
        return 0;
    }
}
