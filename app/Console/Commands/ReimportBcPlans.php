<?php

namespace App\Console\Commands;

use App\Services\BcPlans\LocalBatcher;
use App\Services\BcPlans\PlanSync;
use App\Services\BcPlans\SqlPlanSource;
use App\Services\Combined\CombinedOrders;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReimportBcPlans extends Command
{
    protected $signature = 'bc:reimport-plans
        {--commit : drop and import; without it nothing is changed}';

    protected $description = 'Drop the planned orders nobody has worked on in WMS and read them again from BC (SQL route). Dry run unless --commit.';

    private const TABLES = ['bc_plan_batches', 'bc_plan_order_components', 'bc_plan_orders'];

    public function handle()
    {
        // BC must give a usable answer before anything is dropped.
        $source = new SqlPlanSource();
        try {
            $bc = DB::connection(config('bc_plan.sql.connection'))->selectOne('SELECT @@SERVERNAME AS s, DB_NAME() AS d');
            if (!$source->publishedMode()) {
                $this->error("BC ({$bc->s}/{$bc->d}) has no WMS plan fields, so pushed orders would be missed. Nothing was changed.");
                return 1;
            }
            $found = $source->fetchChanged(null)['plans'];
        } catch (\Throwable $e) {
            // The driver's message can name the login: keep it out of the console.
            $this->error('BC could not be read (check the BC connection settings). Nothing was changed.');
            return 1;
        }
        $wms = DB::selectOne('SELECT @@SERVERNAME AS s, DB_NAME() AS d');
        $keep = $this->workedOn();
        $drop = DB::table('bc_plan_orders')->whereNotIn('plan_no', $keep ?: [''])->pluck('plan_no')->all();
        $missing = array_diff(
            DB::table('bc_plan_orders')->whereIn('plan_no', array_slice($drop, 0, 2000))->whereIn('status', ['firm_planned', 'released', 'open'])->pluck('plan_no')->all(),
            array_column($found, 'plan_no')
        );
        $this->info("WMS {$wms->s}/{$wms->d}, BC {$bc->s}/{$bc->d}");
        $this->line('BC has ' . count($found) . ' order(s), ' . count(array_filter($found, fn($p) => preg_match('/^[JK]/', $p['item_no']))) . ' of packed items');
        $this->line('To drop: ' . count($drop) . '; kept because they were worked on: ' . (implode(', ', $keep) ?: 'none'));
        if ($missing) {
            $this->warn(count($missing) . ' active order(s) in WMS are not in BC any more (or are too old) and will not come back: '
                . implode(', ', array_slice($missing, 0, 10)) . (count($missing) > 10 ? ' ...' : ''));
        }
        if (!$found) {
            $this->error('BC returned no orders. Nothing was changed.');
            return 1;
        }
        if (!$this->option('commit')) {
            $this->info('Dry run: nothing was changed. Add --commit to do it.');
            return 0;
        }

        $file = $this->backup();
        $this->info("Backup: {$file}");
        $stats = DB::transaction(function () {
            // Checked again inside the transaction: a batch may have been started in the meantime.
            $keep = $this->workedOn();
            $pending = DB::table('combined_orders')->where('status', 'pending')->whereNull('converted_at')
                ->whereNotIn('plan_no', $keep ?: [''])->pluck('id');
            foreach ($pending->chunk(1000) as $ids) {
                DB::table('combined_order_batches')->whereIn('order_id', $ids)->delete();
                DB::table('combined_orders')->whereIn('id', $ids)->delete();
            }
            foreach (self::TABLES as $table) {
                DB::table($table)->whereNotIn('plan_no', $keep ?: [''])->delete();
            }
            $stats = (new PlanSync(new SqlPlanSource()))->syncChanged(false, true);
            (new LocalBatcher())->run();
            return $stats; // an error anywhere above puts every plan back
        });
        $this->info("Imported: {$stats['fetched']} read, {$stats['created']} created, {$stats['batches']} batches.");
        if (CombinedOrders::enabled()) {
            $s = (new CombinedOrders())->plan();
            $this->info("Combined orders: {$s['created']} created, " . count($s['no_recipe']) . ' plan(s) without a usable recipe.');
        }
        return 0;
    }

    /** @return string[] plans with weighings, postings, started batches or combined orders under way */
    private function workedOn(): array
    {
        return collect()
            ->merge(DB::table('plan_batch_weighings')->distinct()->pluck('plan_no'))
            ->merge(DB::table('generated_production_orders')->whereNotNull('plan_order_no')->distinct()->pluck('plan_order_no'))
            ->merge(DB::table('idt_transfers')->whereNotNull('plan_order_no')->distinct()->pluck('plan_order_no'))
            ->merge(DB::table('bc_plan_batches')->where(fn($q) => $q->whereIn('wms_status', ['in_progress', 'completed'])->orWhereNotNull('wms_order_no'))
                ->distinct()->pluck('plan_no'))
            ->merge(DB::table('combined_orders')->whereIn('status', ['stuffed', 'closed'])->whereNotNull('plan_no')->distinct()->pluck('plan_no'))
            ->merge(DB::table('bc_plan_orders')->whereIn('status', ['closing', 'purging'])->pluck('plan_no'))
            ->filter()->unique()->values()
            ->pipe(fn($all) => $all->isEmpty() ? [] : DB::table('bc_plan_orders')->pluck('plan_no')->intersect($all)->values()->all());
    }

    private function backup(): string
    {
        $dir = storage_path('app/backups');
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $copy = [];
        foreach (array_merge(self::TABLES, ['bc_sync_state', 'combined_orders', 'combined_order_batches']) as $table) {
            $copy[$table] = DB::table($table)->get()->all();
        }
        $file = $dir . DIRECTORY_SEPARATOR . 'plans-before-reimport-' . date('Ymd-His') . '.json';
        $json = json_encode($copy);
        if ($json === false || file_put_contents($file, $json) !== strlen($json)) {
            throw new \RuntimeException('The backup could not be written. Nothing was changed.');
        }
        return $file;
    }
}
