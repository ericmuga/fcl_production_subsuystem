<?php

namespace App\Http\Controllers;

use App\Exports\DemandExport;
use App\Models\Helpers;
use App\Services\Combined\ChoppingPlan;
use App\Services\Combined\CombinedOrderException;
use App\Services\Combined\CombinedOrders;
use App\Services\Combined\Demand;
use Brian2694\Toastr\Facades\Toastr;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

/** Combined orders: the stuffing station (input), the packing station (output), the order list and the demand view. */
class CombinedOrderController extends Controller
{
    /** Orders shown on a station, oldest first; the list says so when there are more. */
    private const LIST_LIMIT = 500;

    private $orders;

    public function __construct(CombinedOrders $orders)
    {
        $this->middleware('auth');
        $this->middleware(function ($request, $next) {
            abort_unless(CombinedOrders::enabled(), 404);
            return $next($request);
        });
        $this->orders = $orders;
    }

    private function query(array $statuses)
    {
        return DB::table('combined_orders AS o')
            ->leftJoin('combined_recipes AS r', 'r.code', '=', 'o.recipe_code')
            ->whereIn('o.status', $statuses)
            ->select('o.*', 'r.description', 'r.filled_item', 'r.mass_qty', 'r.batch_size', 'r.packed_from', 'r.steps',
                DB::raw('(SELECT COUNT(*) FROM combined_order_batches b WHERE b.order_id = o.id) AS batches'));
    }

    /** One workdate and area, with counters calculated before the operator's status filter. */
    private function station(Request $request, string $station)
    {
        $data = $request->validate([
            'workdate' => 'nullable|date_format:Y-m-d',
            'status' => 'nullable|in:all,planned,in_progress,completed,cancelled',
        ]);
        $areas = config('combined.areas');
        $filter = [
            'area' => isset($areas[$request->input('area')]) ? $request->input('area') : 'all',
            'workdate' => $data['workdate'] ?? today()->toDateString(),
            'status' => $data['status'] ?? 'all',
            'areas' => array_keys($areas),
        ];
        $query = $this->query(['pending', 'stuffed', 'closed', 'cancelled'])
            ->whereDate('o.plan_date', $filter['workdate'])
            ->when($filter['area'] !== 'all', fn($q) => $q->whereIn('r.packed_from', $areas[$filter['area']]));
        $filter['stats'] = array_fill_keys(['planned', 'in_progress', 'completed', 'cancelled'], 0);
        foreach ((clone $query)->get() as $row) {
            $filter['stats'][\App\Services\Combined\StationState::of($row, $station)]++;
        }
        if ($station === 'packing') {
            foreach ((new \App\Services\Combined\StandalonePackingPlans())->forDay($filter['workdate'], $filter['area']) as $plan) {
                $filter['stats'][$plan->capture_state]++;
            }
        }
        if ($station === 'stuffing') {
            foreach ((new \App\Services\Combined\UpstreamOrders())->listing('Stuffing', $filter['workdate']) as $o) {
                $filter['stats'][$o->status]++;
            }
        }
        $state = \App\Services\Combined\StationState::sql($station);
        $query->when($filter['status'] !== 'all', fn($q) => $q->whereRaw("($state) = ?", [$filter['status']]));
        return [$query, $filter];
    }

    /** Errors meant for the operator go back to the form; a confirmable one lets them repeat the action. */
    private function attempt(callable $action, $back)
    {
        try {
            return $action();
        } catch (CombinedOrderException $e) {
            Toastr::error($e->getMessage(), 'Combined orders');
            return $back->withInput()->with('confirmable', $e->confirmable ? $e->getMessage() : null);
        }
    }

    // ---------------- stations ----------------

    public function stuffing(Request $request)
    {
        if ($request->filled('order')) {
            $selected = DB::table('combined_orders')->where('id', $request->integer('order'))->first();
            abort_unless($selected, 404);
            $source = (new \App\Services\Combined\ChoppingHandoff())->sources(substr($selected->plan_date, 0, 10))
                ->first(fn($s) => $s->targets->contains('key', 'combined:'.$selected->id));
            return redirect()->route('stuffing_weights', array_filter(['workdate' => substr($selected->plan_date, 0, 10), 'chopping_run' => $source->run_row_id ?? null]));
        }
        $this->orders->plan();
        $title = 'Stuffing Station';
        [$query, $filter] = $this->station($request, 'stuffing');
        $upstreamStuffing = (new \App\Services\Combined\UpstreamOrders())->listing('Stuffing', $filter['workdate'])
            ->filter(fn($o) => $filter['status'] === 'all' || $o->status === $filter['status']);
        $filter['total'] = (clone $query)->count();
        $list = $query
            ->orderByRaw("CASE o.status WHEN 'stuffed' THEN 0 ELSE 1 END")
            ->orderBy('o.plan_date')->orderBy('o.mass_item')->orderBy('o.batch_seq')->limit(self::LIST_LIMIT)->get();
        $order = $request->filled('order') ? $list->firstWhere('id', (int) $request->order) : null;
        $weighings = $order ? $this->weighings($order->id, 'input') : collect();
        $alternatives = $order ? $this->orders->alternatives($order) : collect();
        $scale = DB::table('scale_configs')->where('section', 'stuffing')->first();
        $vessels = PlanWeighingController::vesselsFor('Stuffing');
        $defaultTare = (float) ($scale->tareweight ?? 40);
        return view('combined.stuffing', $this->shared() + compact('title', 'list', 'order', 'filter', 'weighings', 'alternatives', 'scale', 'vessels', 'defaultTare', 'upstreamStuffing'));
    }

    private function weighings(int $orderId, string $role)
    {
        return DB::table('combined_order_weighings AS w')->leftJoin('users AS u', 'u.id', '=', 'w.user_id')
            ->where('w.order_id', $orderId)->where('w.role', $role)->orderByDesc('w.id')->select('w.*', 'u.username')->get();
    }

    private function shared(): array
    {
        return ['shifts' => config('combined.shifts'), 'currentShift' => CombinedOrders::currentShift()];
    }

    public function scaleReading(Request $request)
    {
        $scale = DB::table('scale_configs')->where('section', 'stuffing')->first();
        if (!$scale) {
            return response()->json(['success' => false, 'message' => 'No stuffing scale is set up.'], 422);
        }
        return PlanWeighingController::fetchWeight((string) $scale->ip_address, (string) $scale->comport, $request);
    }

    public function saveInput(Request $request, int $id)
    {
        $data = $request->validate([
            'gross' => 'required|numeric|gt:0|max:10000',
            'vessel_id' => 'nullable|integer',
            'production_date' => 'required|date_format:Y-m-d',
            'shift' => 'nullable|in:'.implode(',', array_keys(config('combined.shifts'))),
            'manual_weight' => 'nullable',
        ]);
        $back = redirect()->route('combined_stuffing', ['order' => $id, 'workdate' => DB::table('combined_orders')->where('id', $id)->value('plan_date')]);
        return $this->attempt(function () use ($data, $request, $id, $back) {
            // The tare comes from the set-up, not from the browser.
            $vessel = !empty($data['vessel_id']) ? PlanWeighingController::vesselsFor('Stuffing')->firstWhere('id', (int) $data['vessel_id']) : null;
            $tare = $vessel ? (float) $vessel->tare_kg : (float) (DB::table('scale_configs')->where('section', 'stuffing')->value('tareweight') ?? 40);
            $net = round((float) $data['gross'] - $tare, 2);
            if ($net <= 0) {
                throw new CombinedOrderException("Net weight is {$net} kg: the reading must be more than the vessel ({$tare} kg).");
            }
            $o = $this->orders->recordInput($id, $net, Carbon::parse($data['production_date']), $data['shift'] ?? null, Auth::id(), $request->has('manual_weight'));
            Toastr::success("Batch {$o->batch_no}: {$net} kg of {$o->mass_item} saved.", 'Stuffing');
            return $back;
        }, $back);
    }

    public function convert(Request $request, int $id)
    {
        $data = $request->validate(['item_no' => 'required|string|max:30', 'reason' => 'nullable|string|max:150',
            'station' => 'required|in:stuffing,packing', 'confirmed' => 'nullable|boolean']);
        $back = redirect()->route('combined_' . $data['station'], ['order' => $id, 'workdate' => DB::table('combined_orders')->where('id', $id)->value('plan_date')]);
        return $this->attempt(function () use ($data, $request, $id, $back) {
            $o = $this->orders->convert($id, $data['item_no'], $data['reason'] ?? null, Auth::id(), $request->boolean('confirmed'));
            Toastr::success("Batch {$o->batch_no} is now {$o->item_no}. " . ($o->plan_no ? "It counts towards BC order {$o->plan_no}."
                : 'BC has no open order for it, so it goes to BC without one.'), 'Product changed');
            return $back;
        }, $back);
    }

    public function packing(Request $request)
    {
        if ($request->filled('order')) {
            $selected = DB::table('combined_orders')->where('id', $request->integer('order'))->first();
            abort_unless($selected, 404);
            if (DB::table('combined_recipes')->where('code', $selected->recipe_code)->value('packed_from') === '2055') {
                return redirect()->route('sausage_idt', ['plan' => $selected->plan_no, 'incoming' => ['combined:'.$selected->id]]);
            }
        }
        $this->orders->plan();
        $title = 'Packing Station';
        [$query, $filter] = $this->station($request, 'packing');
        $packingPlans = (new \App\Services\Combined\StandalonePackingPlans())->forDay($filter['workdate'], $filter['area'])
            ->filter(fn($p) => $filter['status'] === 'all' || $p->capture_state === $filter['status']);
        $filter['total'] = (clone $query)->count();
        $list = $query->orderByRaw("CASE o.status WHEN 'stuffed' THEN 0 ELSE 1 END")
            ->orderBy('o.production_date')->orderBy('o.item_no')->orderBy('o.batch_seq')->limit(self::LIST_LIMIT)->get();
        $order = $request->filled('order') ? $list->firstWhere('id', (int) $request->order) : null;
        $weighings = $order ? $this->weighings($order->id, 'output') : collect();
        $alternatives = $order && (float) $order->output_kg <= 0 ? $this->orders->alternatives($order) : collect();
        $item = $order ? DB::table('items')->where('code', $order->item_no)->first(['qty_per_unit_of_measure', 'unit_count_per_crate', 'description']) : null;
        $chillers = DB::table('chillers')->select('chiller_code', 'location_code', 'description')->get();
        return view('combined.packing', $this->shared() + compact('title', 'list', 'order', 'filter', 'weighings', 'alternatives', 'item', 'chillers', 'packingPlans'));
    }

    /** The same fields and calculation as the despatch IDT screen; the weight is worked out again here. */
    public function saveOutput(Request $request, int $id, Helpers $helpers)
    {
        $data = $request->validate([
            'chiller_code' => 'required|string', 'for_export' => 'required|in:0,1',
            'total_crates' => 'required|integer|min:1', 'full_crates' => 'required|integer|min:0|lte:total_crates',
            'incomplete_pieces' => 'nullable|integer|min:0', 'unit_crate_count' => 'nullable|integer|min:1',
            'desc' => 'nullable|required_if:for_export,1|string|max:100', 'order_no' => 'nullable|required_if:for_export,1|string|max:50',
            'shift' => 'nullable|in:'.implode(',', array_keys(config('combined.shifts'))), 'last' => 'required|in:0,1', 'confirmed' => 'nullable|boolean',
        ]);
        $back = redirect()->route('combined_packing', ['order' => $id, 'workdate' => DB::table('combined_orders')->where('id', $id)->value('plan_date')]);
        return $this->attempt(function () use ($data, $request, $id, $back, $helpers) {
            $code = DB::table('combined_orders')->where('id', $id)->value('item_no');
            $item = DB::table('items')->where('code', $code)->first(['qty_per_unit_of_measure', 'unit_count_per_crate']);
            if (!$item || (float) $item->qty_per_unit_of_measure <= 0) {
                throw new CombinedOrderException("{$code} has no unit weight in the item list, so the weight cannot be worked out.");
            }
            // As on the IDT screen, the crate count can only be changed for export.
            $perCrate = $data['for_export'] === '1' && !empty($data['unit_crate_count']) ? (int) $data['unit_crate_count'] : (int) $item->unit_count_per_crate;
            $full = (int) $data['full_crates'];
            $loose = (int) ($data['incomplete_pieces'] ?? 0);
            $diff = (int) $data['total_crates'] - $full;
            if ($perCrate <= 0 || $diff > 1 || ($diff === 1 && ($loose < 1 || $loose >= $perCrate)) || ($diff === 0 && $loose > 0)) {
                throw new CombinedOrderException('Check the crates: at most one crate can be incomplete, with fewer pieces than a full one.');
            }
            $pieces = $full * $perCrate + $loose;
            $o = $this->orders->recordOutput($id, [
                'location_code' => $helpers->getLocationCode($data['for_export'], '3535'), 'chiller_code' => $data['chiller_code'],
                'total_crates' => $data['total_crates'], 'full_crates' => $full, 'incomplete_crate_pieces' => $loose,
                'total_pieces' => $pieces, 'total_weight' => round($pieces * (float) $item->qty_per_unit_of_measure, 2),
                'transfer_type' => $data['for_export'], 'description' => $data['desc'] ?? null, 'order_no' => $data['order_no'] ?? null,
            ], $data['last'] === '1', $data['shift'] ?? null, Auth::id(), $request->boolean('confirmed'));
            if ($o->status !== 'closed') {
                Toastr::success("Batch {$o->batch_no}: transfer saved, " . number_format($o->output_kg, 2) . ' kg so far. The order stays open.', 'Packing');
                return $back;
            }
            Toastr::success("Batch {$o->batch_no} closed as {$o->order_no}: " . number_format($o->input_kg, 2) . ' kg in, '
                . number_format($o->output_kg, 2) . ' kg out. ' . $this->orders->send($o, Auth::user()->username ?? null), 'Packing');
            return redirect()->route('combined_packing');
        }, $back);
    }

    // ---------------- order list ----------------

    public function index(Request $request)
    {
        $this->orders->plan();
        $title = 'Planned Orders';
        $date = $request->validate(['workdate' => 'nullable|date_format:Y-m-d']);
        $from = $to = $date['workdate'] ?? today()->toDateString();
        // The section filter is clearable; the status follows the selected station.
        $step = in_array($request->input('step'), ['stuffing', 'packing'], true) ? $request->input('step') : 'all';
        $status = $request->input('status', 'all');
        $statuses = ['pending', 'stuffed', 'closed', 'cancelled'];
        $area = isset(config('combined.areas')[$request->input('area')]) ? $request->input('area') : 'all';
        $areas = array_keys(config('combined.areas'));
        $packingPlans = $step === 'stuffing' ? collect() : (new \App\Services\Combined\StandalonePackingPlans())->forDay($from, $area)
            ->filter(fn($p) => $status === 'all' || $p->capture_state === $status);
        $orders = $this->query($statuses)
            ->when(in_array($status, ['planned', 'in_progress', 'completed', 'cancelled']), fn($q) => $q->whereRaw('('.\App\Services\Combined\StationState::sql($step === 'stuffing' ? 'stuffing' : 'packing').') = ?', [$status]))
            ->when($area !== 'all', fn($q) => $q->whereIn('r.packed_from', config('combined.areas')[$area]))
            ->addSelect(DB::raw("(SELECT MAX(w.shift) FROM combined_order_weighings w WHERE w.order_id = o.id AND w.role = 'input') AS input_shift"),
                DB::raw("(SELECT MAX(w.shift) FROM combined_order_weighings w WHERE w.order_id = o.id AND w.role = 'output') AS output_shift"))
            ->leftJoin('generated_production_orders AS g', fn($j) => $j->on('g.production_order_no', '=', 'o.order_no')->where('g.line_no', 1000))
            ->addSelect('g.bc_status', 'g.bc_status_message')
            ->whereDate('o.plan_date', $from)
            ->orderBy('o.production_date')->orderBy('o.mass_item')->orderBy('o.batch_seq')->limit(1000)->get();
        $multiple = CombinedOrders::multiple();
        return view('combined.index', $this->shared() + compact('title', 'from', 'to', 'status', 'step', 'area', 'areas', 'orders', 'multiple', 'packingPlans'));
    }

    public function lines(int $id)
    {
        $o = DB::table('combined_orders')->where('id', $id)->first();
        abort_unless($o, 404);
        return response()->json(DB::table('generated_production_orders AS g')->leftJoin('items AS i', 'i.code', '=', 'g.item_no')
            ->where('g.process', CombinedOrders::PROCESS)
            ->where(fn($q) => $q->where('g.production_order_no', $o->order_no)->orWhere('g.production_order_no', 'like', $o->order_no . '-%'))
            ->orderBy('g.production_order_no')->orderBy('g.line_no')
            ->get(['g.production_order_no', 'g.line_type', 'g.item_no', 'i.description', 'g.quantity', 'g.uom', 'g.location_code']));
    }

    public function setShift(Request $request)
    {
        $data = $request->validate(['orders' => 'required|array|min:1|max:1000', 'orders.*' => 'integer', 'shift' => 'required|string|max:10']);
        return $this->attempt(function () use ($data) {
            $n = $this->orders->setShift($data['orders'], $data['shift']);
            Toastr::success("{$n} order(s) marked " . config('combined.shifts')[$data['shift']]['name'] . ' shift.', 'Shift');
            return back();
        }, back());
    }

    public function combine(Request $request)
    {
        $data = $request->validate(['multiple' => 'required|integer|min:1|max:' . config('combined.max_multiple')]);
        return $this->attempt(function () use ($data) {
            $s = $this->orders->combine((int) $data['multiple'], Auth::id());
            Toastr::success("{$data['multiple']} batch(es) per order: {$s['removed']} order(s) not started were replaced by {$s['created']}.", 'Batches');
            return back();
        }, back());
    }

    // ---------------- demand and chopping plan ----------------

    private function day(Request $request): string
    {
        return $request->validate(['date' => 'nullable|date_format:Y-m-d'])['date'] ?? today()->toDateString();
    }

    public function demand(Request $request)
    {
        return view('combined.demand', ['title' => 'Demand per Section', 'date' => $this->day($request)]);
    }

    /** Plans due on the day (default), or also the plans of other days worked on it. */
    private function worked(Request $request): bool
    {
        return $request->input('basis') === 'worked';
    }

    /** Plan rows and fulfilment for a day; the worked view also lists what was done without a plan. */
    private function demandFor(string $date, bool $worked): array
    {
        $demand = new Demand();
        $plan = $demand->plan($date, $worked);
        $done = $demand->fulfilment($date, $plan, $worked);
        return [$worked ? Demand::withUnplanned($plan, $done) : $plan, $done, $demand];
    }

    public function demandData(Request $request)
    {
        $date = $this->day($request);
        [$plan, $done, $demand] = $this->demandFor($date, $this->worked($request));
        return response()->json([
            'date' => $date, 'basis' => $this->worked($request) ? 'worked' : 'due', 'sections' => config('combined.sections'), 'plan' => $plan,
            'done' => $done, 'warnings' => array_values($demand->warnings), 'stuffing' => Demand::stuffingBatches($date),
            'runs' => DB::table('chopping_plan_runs')->where('plan_date', $date)->orderBy('mass_item')->orderBy('run_seq')->get()
                ->map(fn($r) => (array) $r + ['batch_size' => ChoppingPlan::batchSize((float) $r->planned_kg, (float) $r->full_run_kg)]),
        ]);
    }

    public function demandExport(Request $request)
    {
        $date = $this->day($request);
        [$plan, $done] = $this->demandFor($date, $this->worked($request));
        $only = array_intersect(config('combined.sections'), explode(',', (string) $request->input('sections')));
        if ($only) {
            $plan = array_values(array_filter($plan, fn($r) => in_array($r['section'], $only, true)));
        }
        return Excel::download(new DemandExport($plan, $done), "demand-{$date}" . ($this->worked($request) ? '-worked' : '') . '.xlsx');
    }

    public function planChopping(Request $request)
    {
        $date = $this->day($request);
        $s = (new ChoppingPlan())->generate($date);
        return response()->json(['message' => "Chopping plan for {$date}: {$s['created']} run(s) added, {$s['removed']} removed."
            . ($s['no_template'] ? ' No chopping template for ' . implode(', ', $s['no_template']) . '.' : '')]);
    }
}
