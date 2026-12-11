<?php

namespace App\Services\Combined;

use App\Services\BcPlans\PlanProcess;
use Illuminate\Support\Facades\DB;

class ChoppingOrders
{
    /** Upstream requirements remain linked to the packing plan that generated them. */
    public function choices(string $date, bool $derive): \Illuminate\Support\Collection
    {
        $plans = DB::table('bc_plan_orders')->whereDate('plan_date', $date)->orderBy('plan_no')->get();
        $rows = collect();
        $demand = $derive ? new Demand() : null;
        foreach ($plans as $plan) {
            $process = $plan->process ?? PlanProcess::for($plan->item_no, $plan->location_code);
            $masses = [];
            if ($process === 'Chopping') {
                $masses[$plan->item_no] = (float) $plan->planned_qty;
            } elseif ($derive && $process === 'Packing') {
                foreach ($demand->plan($date, false, $plan->plan_no) as $r) {
                    if ($r['section'] === 'Chopping') {
                        $masses[$r['item']] = ($masses[$r['item']] ?? 0) + $r['qty'];
                    }
                }
            }
            foreach ($masses as $mass => $qty) {
                // Explicit mass orders take priority over packing-derived requirements.
                if ($process !== 'Chopping' && $plans->contains(fn($p) => $p->item_no === $mass && !in_array($p->status, ['closed', 'withdrawn', 'cancelled']))) {
                    continue;
                }
                $template = DB::table('template_lines')->where('type', 'Output')->where('item_code', $mass)->orderBy('template_no')->value('template_no');
                $runs = DB::table('choppings')->where('plan_order_no', $plan->plan_no)
                    ->when(\Illuminate\Support\Facades\Schema::hasColumn('choppings', 'upstream_order_id'), fn($q) => $q->whereNull('upstream_order_id'))
                    ->where('chopping_id', 'like', $template.'-%')->get();
                $state = in_array($plan->status, ['cancelled', 'withdrawn']) ? 'cancelled'
                    : ($plan->status === 'closed' || ($qty > 0 && $runs->sum('output_kg') >= $qty) ? 'completed'
                        : ($runs->isNotEmpty() ? 'in_progress' : 'planned'));
                $rows->push((object) ['plan_no' => $plan->plan_no, 'item_no' => $mass, 'quantity' => $qty,
                    'template' => $template, 'state' => $state, 'derived' => $process !== 'Chopping', 'runs' => $runs->count()]);
            }
        }
        foreach ((new UpstreamOrders())->listing('Chopping', $date) as $o) {
            $runs = DB::table('choppings')->where('upstream_order_id', $o->id)->count();
            $rows->push((object) ['plan_no' => $o->plan_no, 'item_no' => $o->item_no, 'quantity' => (float) $o->planned_kg,
                'remaining_kg' => max(0, $o->planned_kg - $o->output_kg), 'produced_kg' => (float) $o->output_kg,
                'template' => $o->recipe_code, 'state' => $o->status, 'derived' => true, 'runs' => $runs,
                'upstream_order_id' => $o->id, 'batch_codes' => json_decode($o->batch_codes, true)]);
        }
        return $rows;
    }
}
