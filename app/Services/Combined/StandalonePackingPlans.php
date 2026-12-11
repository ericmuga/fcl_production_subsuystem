<?php

namespace App\Services\Combined;

use App\Services\BcPlans\PlanProcess;
use Illuminate\Support\Facades\DB;

/** BC plans must remain visible even when the combined recipe cannot be used. */
class StandalonePackingPlans
{
    public function forDay(string $date, string $area = 'all'): \Illuminate\Support\Collection
    {
        $plans = DB::table('bc_plan_orders as p')->whereDate('p.plan_date', $date)
            ->whereNotExists(fn($q) => $q->selectRaw('1')->from('combined_orders as o')->whereColumn('o.plan_no', 'p.plan_no'))
            ->when($area !== 'all', fn($q) => $q->where('p.section', $area))
            ->orderBy('p.plan_no')->select('p.*')->get()
            ->filter(fn($p) => ($p->process ?? PlanProcess::for($p->item_no, $p->location_code)) === 'Packing')->values();
        $batches = DB::table('bc_plan_batches')->whereIn('plan_no', $plans->pluck('plan_no'))
            ->select('plan_no', 'wms_status')->get()->groupBy('plan_no');
        $recipes = DB::table('combined_recipes')->whereIn('packed_item', $plans->pluck('item_no'))
            ->select('packed_item', 'status', 'issues')->get()->groupBy('packed_item');
        return $plans->map(function ($p) use ($batches, $recipes) {
            $rows = $batches[$p->plan_no] ?? collect();
            $active = $rows->where('wms_status', '<>', 'cancelled');
            $p->capture_state = in_array($p->status, ['withdrawn', 'cancelled']) ? 'cancelled'
                : ($p->status === 'closed' || ($active->isNotEmpty() && $active->every(fn($b) => $b->wms_status === 'completed')) ? 'completed'
                    : ($rows->contains(fn($b) => in_array($b->wms_status, ['in_progress', 'completed'])) ? 'in_progress' : 'planned'));
            $p->batch_count = $rows->count();
            $p->capture_note = ($recipes[$p->item_no] ?? collect())->pluck('issues')->filter()->unique()->implode('; ')
                ?: 'No combined order is available for this plan.';
            return $p;
        });
    }
}
