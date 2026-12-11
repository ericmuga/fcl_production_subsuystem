<?php

namespace App\Services\Combined;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RoutingMachines
{
    /** Read only: machine choices come from this production order's BC routing. */
    public static function forPlan(string $plan): array
    {
        $c = config('bc_plan.sql');
        $table = $c['company'].'$Prod_ Order Routing Line$'.$c['base_app_id'];
        try {
            return DB::connection($c['connection'])->table($table)
                ->where('Prod_ Order No_', $plan)->where('Type', 1)
                ->whereIn('Status', [2, 3])->orderBy('Operation No_')
                ->get(['No_ as code', 'Description as description'])->unique('code')->values()->all();
        } catch (\Throwable $e) {
            Log::warning('Routing machines unavailable for '.$plan.': '.$e->getMessage());
            return [];
        }
    }
}
