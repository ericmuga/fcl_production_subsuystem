<?php

namespace App\Services\Combined;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Chopping runs prepared from the day's packing and stuffing demand. They are fulfilled on Chopping V2 exactly as today:
 * starting a run takes the next planned run of that mass, closing it records what came out. Runs started without a plan
 * are recorded too, and count towards the day's demand.
 */
class ChoppingPlan
{
    /** @return array{created:int,removed:int,no_template:string[]} */
    public function generate(string $date, ?Demand $demand = null): array
    {
        $demand = $demand ?? new Demand();
        $needs = $demand->masses($date);
        return DB::transaction(function () use ($date, $demand, $needs) {
            DB::table('combined_settings')->where('key', 'batch_multiple')->lockForUpdate()->value('value');
            $stats = ['created' => 0, 'removed' => 0, 'no_template' => []];
            $existing = DB::table('chopping_plan_runs')->where('plan_date', $date)->get()->groupBy('mass_item');
            foreach (array_unique(array_merge(array_keys($needs), $existing->keys()->all())) as $mass) {
                $mass = (string) $mass;
                $recipe = isset($needs[$mass]) ? $demand->chopping($mass) : null;
                $runs = $existing[$mass] ?? collect();
                $pending = $runs->where('status', 'pending')->values();
                $template = null;
                $full = 0.0;
                if ($recipe) {
                    $full = round($recipe->batch * config('combined.chopping_batches_per_run'), 5);
                    $template = $this->template($recipe->recipe, $mass);
                    if (!$template) {
                        $stats['no_template'][] = "{$mass} (recipe {$recipe->recipe})";
                    }
                }
                // Runs under way count at what they were planned for, or a full run.
                $covered = $runs->where('status', 'done')->sum('actual_kg')
                    + $runs->where('status', 'started')->sum(fn($r) => (float) $r->planned_kg ?: (float) $r->full_run_kg ?: $full);
                $left = round(($needs[$mass] ?? 0) - $covered, 3);
                $sizes = [];
                while ($full > 0 && $left > 0.5) {
                    $sizes[] = round(min($full, $left), 3);
                    $left -= $full;
                }
                $same = count($sizes) === $pending->count() && $pending->every(fn($r, $i) => abs((float) $r->planned_kg - $sizes[$i]) < 0.01
                    && $r->template_no === $template);
                if ($same) {
                    continue;
                }
                $stats['removed'] += DB::table('chopping_plan_runs')->whereIn('id', $pending->pluck('id'))->where('status', 'pending')->delete();
                $seq = (int) $runs->where('status', '<>', 'pending')->max('run_seq');
                foreach ($sizes as $kg) {
                    DB::table('chopping_plan_runs')->insert(['plan_date' => $date, 'mass_item' => $mass, 'template_no' => $template,
                        'run_seq' => ++$seq, 'planned_kg' => $kg, 'full_run_kg' => $full, 'status' => 'pending',
                        'created_at' => now(), 'updated_at' => now()]);
                    $stats['created']++;
                }
            }
            return $stats;
        });
    }

    /** The Chopping V2 template of a recipe: the same number, or another template that makes the mass. */
    private function template(string $recipe, string $mass): ?string
    {
        $makes = DB::table('template_lines')->where('type', 'Output')->where('item_code', $mass)->orderBy('template_no')->pluck('template_no');
        return $makes->contains($recipe) ? $recipe : $makes->first();
    }

    /** Batch size option of Chopping V2 (quarter, half, full, one and a half) nearest to the planned kg. */
    public static function batchSize(float $kg, float $full): float
    {
        if ($full <= 0) {
            return 1;
        }
        return collect([0.25, 0.5, 1, 1.5])->sortBy(fn($o) => abs($o - $kg / $full))->first();
    }

    /** A run was started on Chopping V2. Never stops the run from starting. */
    public function started(int $rowId, string $choppingId, string $templateNo, ?string $workdate = null): void
    {
        try {
            DB::transaction(function () use ($rowId, $choppingId, $templateNo, $workdate) {
                $mass = DB::table('template_lines')->where('template_no', $templateNo)->where('type', 'Output')->value('item_code');
                if (!$mass) {
                    return;
                }
                $today = $workdate ?? today()->toDateString();
                $link = ['status' => 'started', 'chopping_row_id' => $rowId, 'chopping_id' => $choppingId,
                    'template_no' => $templateNo, 'updated_at' => now()];
                $next = DB::table('chopping_plan_runs')->where('plan_date', $today)->where('mass_item', $mass)->where('status', 'pending')
                    ->orderBy('run_seq')->lockForUpdate()->first();
                if ($next) {
                    DB::table('chopping_plan_runs')->where('id', $next->id)->update($link);
                    return;
                }
                DB::table('chopping_plan_runs')->insert($link + ['plan_date' => $today, 'mass_item' => $mass, 'created_at' => now(),
                    'run_seq' => 1 + (int) DB::table('chopping_plan_runs')->where('plan_date', $today)->where('mass_item', $mass)->max('run_seq')]);
            });
        } catch (\Throwable $e) {
            Log::warning("Chopping plan: run {$choppingId} not linked: " . $e->getMessage());
        }
    }

    /** A run was closed with this output. Never stops the run from closing. */
    public function finished(string $choppingId, $from, $to, ?float $kg): void
    {
        try {
            $rowId = DB::table('choppings')->where('chopping_id', $choppingId)->whereBetween('created_at', [$from, $to])->max('id');
            if ($rowId) {
                DB::table('chopping_plan_runs')->where('chopping_row_id', $rowId)
                    ->update(['status' => 'done', 'actual_kg' => $kg ?? 0, 'updated_at' => now()]);
            }
        } catch (\Throwable $e) {
            Log::warning("Chopping plan: run {$choppingId} not completed: " . $e->getMessage());
        }
    }
}
