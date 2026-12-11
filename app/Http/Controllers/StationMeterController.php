<?php

namespace App\Http\Controllers;

use App\Services\Combined\RoutingMachines;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StationMeterController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function save(Request $request, string $station, int $id)
    {
        abort_unless(in_array($station, ['stuffing', 'packing', 'chopping', 'stuff_up', 'pack_up'], true), 404);
        $data = $request->validate([
            'machine' => 'required|string|max:50',
            'starting_value' => 'nullable|required_with:ending_value|numeric|min:0',
            'ending_value' => 'nullable|numeric|min:0|gte:starting_value',
        ]);
        DB::transaction(function () use ($request, $station, $id, $data) {
            $local = in_array($station, ['stuff_up', 'pack_up']);
            $order = DB::table($local ? 'upstream_orders' : ($station === 'chopping' ? 'choppings' : 'combined_orders'))->where('id', $id)->lockForUpdate()->first();
            abort_unless($order, 404);
            abort_if($station === 'chopping' ? (int) $order->status !== 0 : in_array($order->status, ['closed', 'completed', 'cancelled']), 409, 'This order is already posted or cancelled.');
            $plan = $station === 'chopping' ? $order->plan_order_no : $order->plan_no;
            $planStatus = DB::table('bc_plan_orders')->where('plan_no', $plan)->value('status');
            abort_if(!$planStatus || in_array($planStatus, ['closed', 'withdrawn', 'cancelled']), 409, 'This plan is no longer available for capture.');
            abort_unless(collect(RoutingMachines::forPlan((string) $plan))->contains('code', $data['machine']), 422, 'Select a machine from the order routing.');
            $existing = DB::table('station_meter_readings')->where('station', $station)->where('order_id', $id)->first();
            // Read the preceding capture, never a later order when editing an existing reading.
            $previous = DB::table('station_meter_readings')->where('machine', $data['machine'])
                ->where(fn($q) => $q->where('station', '<>', $station)->orWhere('order_id', '<>', $id))
                ->when($existing, fn($q) => $q->where('id', '<', $existing->id))
                ->whereNotNull('ending_value')->orderByDesc('id')->lockForUpdate()->first();
            if ($previous && !isset($data['starting_value'])) {
                $data['starting_value'] = $previous->ending_value;
            }
            if ($previous && isset($data['starting_value'])) {
                abort_if(abs((float) $data['starting_value'] - (float) $previous->ending_value) > 0.0005, 422,
                    'Starting value must match the previous order ending value: '.$previous->ending_value);
            }
            if ($existing) {
                $next = DB::table('station_meter_readings')->where('machine', $existing->machine)->where('id', '>', $existing->id)
                    ->orderBy('id')->lockForUpdate()->first();
                abort_if($next && ($data['machine'] !== $existing->machine || !isset($data['ending_value'])
                    || abs((float) $data['ending_value'] - (float) $next->starting_value) > 0.0005), 422,
                    'This ending value is already the starting value of the next order.');
            }
            DB::table('station_meter_readings')->updateOrInsert(['station' => $station, 'order_id' => $id], $data + [
                'plan_no' => $plan, 'user_id' => $request->user()->id,
                'created_at' => $existing->created_at ?? now(), 'updated_at' => now(),
            ]);
        });
        return back()->with('meter_saved', true);
    }
}
