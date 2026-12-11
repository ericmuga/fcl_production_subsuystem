<?php

namespace App\Http\Controllers;

use App\Services\Combined\ChoppingOrders;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ChoppingOrdersController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function index(Request $request, ChoppingOrders $orders)
    {
        $data = $request->validate(['workdate' => 'nullable|date_format:Y-m-d', 'status' => 'nullable|in:all,planned,in_progress,completed,cancelled']);
        $workdate = $data['workdate'] ?? today()->toDateString();
        $status = $data['status'] ?? 'all';
        $derive = $request->boolean('derive');
        $choices = $orders->choices($workdate, $derive);
        $stats = $choices->countBy('state');
        $choices = $choices->filter(fn($r) => $status === 'all' || $r->state === $status);
        return view('chopping.orders', compact('workdate', 'status', 'derive', 'choices', 'stats') + ['title' => 'Chopping planned orders']);
    }

    public function attach(Request $request, int $id, ChoppingOrders $orders)
    {
        $data = $request->validate(['plan' => 'required|string|max:50', 'template' => 'required|string|max:50', 'workdate' => 'required|date_format:Y-m-d', 'upstream' => 'nullable|integer']);
        $choice = $orders->choices($data['workdate'], $request->boolean('derive'))->first(fn($c) => $c->plan_no === $data['plan'] && $c->template === $data['template'] && (int) ($c->upstream_order_id ?? 0) === $request->integer('upstream'));
        abort_unless($choice && in_array($choice->state, ['planned', 'in_progress']), 422, 'Select an unposted plan.');
        DB::transaction(function () use ($data, $id) {
            $plan = DB::table('bc_plan_orders')->where('plan_no', $data['plan'])->lockForUpdate()->first();
            abort_unless($plan && !in_array($plan->status, ['closed', 'withdrawn', 'cancelled']), 409, 'This plan is no longer available for capture.');
            $run = DB::table('choppings')->where('id', $id)->lockForUpdate()->first();
            abort_unless($run && !$run->plan_order_no && (int) $run->status === 0
                && str_starts_with($run->chopping_id, $data['template'].'-'), 409, 'This run is already linked, posted, or uses another template.');
            DB::table('choppings')->where('id', $id)->update(['plan_order_no' => $data['plan'], 'workdate' => $data['workdate'], 'upstream_order_id' => $data['upstream'] ?? null, 'updated_at' => now()]);
            if (!empty($data['upstream'])) {
                DB::table('upstream_orders')->where('id', $data['upstream'])->update(['status' => 'in_progress', 'updated_at' => now()]);
            }
        });
        return redirect()->route('chopping_weigh', $data + ['derive' => (int) $request->boolean('derive')]);
    }
}
