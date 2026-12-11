<?php

namespace App\Http\Controllers;

use App\Services\Combined\UpstreamOrders;
use Illuminate\Http\Request;

class UpstreamOrderController extends Controller
{
    public function __construct() { $this->middleware('auth'); }

    public function generate(Request $request, string $process, UpstreamOrders $orders)
    {
        $data = $request->validate(['workdate' => 'required|date_format:Y-m-d', 'batches_per_run' => 'nullable|integer|min:1|max:10']);
        abort_unless(in_array($process, ['stuffing', 'chopping']), 404);
        $result = $process === 'stuffing' ? $orders->stuffing($data['workdate'], $request->user()->id)
            : ['created' => $orders->chopping($data['workdate'], (int) ($data['batches_per_run'] ?? 2), $request->user()->id)];
        return redirect()->route($process === 'stuffing' ? 'combined_stuffing' : 'chopping_orders', ['workdate' => $data['workdate']])
            ->with('upstream_message', $result['created'].' '.$process.' orders generated.'.(!empty($result['skipped']) ? ' '.$result['skipped'].' plans have no validated recipe.' : ''));
    }

    public function stuffing(Request $request, UpstreamOrders $orders)
    {
        $request->validate(['workdate' => 'nullable|date_format:Y-m-d', 'orders' => 'nullable|array', 'orders.*' => 'integer']);
        $sources = (new \App\Services\Combined\ChoppingHandoff())->sources($request->input('workdate'));
        $ids = $request->input('orders', []);
        $source = $ids ? $sources->first(fn($s) => $s->targets->contains(fn($o) => in_array($o->id, $ids))) : $sources->first();
        return redirect()->route('stuffing_weights', array_filter(['workdate' => $request->input('workdate'), 'chopping_run' => $source->run_row_id ?? null]));
    }

    public function weigh(Request $request, UpstreamOrders $orders)
    {
        abort(422, 'Use Receive IDT / Stuffing and select a completed chopping run.');
    }
}
