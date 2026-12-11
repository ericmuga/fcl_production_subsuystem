<?php

namespace App\Http\Controllers;

use App\Services\Combined\UpstreamOrders;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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
        $data = $request->validate(['workdate' => 'nullable|date_format:Y-m-d', 'orders' => 'nullable|array', 'orders.*' => 'integer']);
        $workdate = $data['workdate'] ?? today()->toDateString();
        $list = $orders->listing('Stuffing', $workdate);
        $ids = $data['orders'] ?? [];
        if (!$ids) {
            $first = $list->whereIn('status', ['planned', 'in_progress'])->first();
            $ids = $first ? $list->where('plan_no', $first->plan_no)->where('input_item', $first->input_item)->whereIn('status', ['planned', 'in_progress'])->take(2)->pluck('id')->all() : [];
        }
        $selected = $list->whereIn('id', $ids)->values();
        $stats = $list->countBy('status');
        $scale = DB::table('scale_configs')->where('section', 'stuffing')->first();
        $weighedEntries = DB::table('idt_transfers')->whereIn('batch_no', $selected->pluck('batch_no'))
            ->where('transfer_from', '')->orderByDesc('id')->get();
        return view('combined.upstream_stuffing', compact('list', 'selected', 'workdate', 'stats', 'scale', 'weighedEntries') + ['title' => 'Planned Stuffing Capture']);
    }

    public function weigh(Request $request, UpstreamOrders $orders)
    {
        $data = $request->validate(['orders' => 'required|array|min:1|max:10', 'orders.*' => 'required|integer|distinct',
            'gross' => 'required|numeric|gt:0', 'workdate' => 'required|date_format:Y-m-d',
            'shift' => 'nullable|in:'.implode(',', array_keys(config('combined.shifts')))]);
        $tare = (float) (DB::table('scale_configs')->where('section', 'stuffing')->value('tareweight') ?? 40);
        $orders->weigh($data['orders'], round($data['gross'] - $tare, 5), $request->user()->id, $data['shift'] ?? null);
        return redirect()->route('upstream_stuffing', ['workdate' => $data['workdate'], 'orders' => $data['orders']])->with('upstream_message', 'Stuffing weighing saved for the selected planned batches.');
    }
}
