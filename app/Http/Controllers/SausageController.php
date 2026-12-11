<?php

namespace App\Http\Controllers;

use App\Services\Combined\CombinedOrders;
use App\Exports\GeneratedProductionOrdersExport;
use App\Exports\SausageEntriesExport;
use App\Exports\StuffingWeightsHistoryExport;
use App\Models\Helpers;
use App\Models\SausageEntry;
use App\Services\BcPlans\PlanResolver;
use App\Services\Stuffing\ProductionDataWriter;
use Brian2694\Toastr\Facades\Toastr;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Facades\Excel;

class SausageController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth')->except(['insertBarcodes', 'lastInsert']);
    }

    public function index()
    {
        $title = "Dashboard";

        $total_tonnage = DB::table('sausage_entries')
            ->whereDate('sausage_entries.created_at', today())
            ->leftJoin('items', 'sausage_entries.barcode', '=', 'items.barcode')
            ->sum(DB::raw('1 * items.qty_per_unit_of_measure'));

        $total_entries =  DB::table('sausage_entries')
            ->whereDate('sausage_entries.created_at', today())
            ->leftJoin('items', 'sausage_entries.barcode', '=', 'items.barcode')
            ->count('sausage_entries.barcode');

        $highest_product = DB::table('sausage_entries')
            ->whereDate('sausage_entries.created_at', today())
            ->leftJoin('items', 'sausage_entries.barcode', '=', 'items.barcode')
            ->where('items.code', '!=', null)
            ->select('sausage_entries.barcode', 'items.code', 'items.description', DB::raw('COUNT(sausage_entries.barcode) as total_count'), 'items.qty_per_unit_of_measure')
            ->groupBy('sausage_entries.barcode', 'items.code', 'items.description', 'items.qty_per_unit_of_measure')
            ->orderBy('total_count', 'DESC')
            ->limit(1)
            ->get()->toArray();

        $lowest_product = DB::table('sausage_entries')
            ->whereDate('sausage_entries.created_at', today())
            ->leftJoin('items', 'sausage_entries.barcode', '=', 'items.barcode')
            ->where('items.code', '!=', null)
            ->select('sausage_entries.barcode', 'items.code', 'items.description', DB::raw('COUNT(sausage_entries.barcode) as total_count'), 'items.qty_per_unit_of_measure')
            ->groupBy('sausage_entries.barcode', 'items.code', 'items.description', 'items.qty_per_unit_of_measure')
            ->orderBy('total_count', 'ASC')
            ->limit(1)
            ->get()->toArray();

        $wrong_entries =  DB::table('sausage_entries')
            ->whereDate('sausage_entries.created_at', today())
            ->where('items.code', null)
            ->leftJoin('items', 'sausage_entries.barcode', '=', 'items.barcode')
            ->count('sausage_entries.barcode');

        $transfers = DB::table('idt_transfers')
            ->whereDate('idt_transfers.created_at', today())
            ->whereIn('idt_transfers.transfer_from', ['2055', '1570'])
            ->select(
                DB::raw('SUM(CASE WHEN idt_transfers.transfer_from = 2055 THEN idt_transfers.total_pieces ELSE 0 END) as total_pieces_2055'),
                DB::raw('SUM(CASE WHEN idt_transfers.transfer_from = 2055 THEN idt_transfers.total_weight ELSE 0 END) as total_weight_2055'),
                DB::raw('SUM(CASE WHEN idt_transfers.transfer_from = 2055 THEN idt_transfers.receiver_total_pieces ELSE 0 END) as received_pieces_2055'),
                DB::raw('SUM(CASE WHEN idt_transfers.transfer_from = 2055 THEN idt_transfers.receiver_total_weight ELSE 0 END) as received_weight_2055'),

                DB::raw('SUM(CASE WHEN idt_transfers.transfer_from = 1570 THEN idt_transfers.total_pieces ELSE 0 END) as total_pieces_1570'),
                DB::raw('SUM(CASE WHEN idt_transfers.transfer_from = 1570 THEN idt_transfers.total_weight ELSE 0 END) as total_weight_1570'),
                DB::raw('SUM(CASE WHEN idt_transfers.transfer_from = 1570 THEN idt_transfers.receiver_total_pieces ELSE 0 END) as received_pieces_1570'),
                DB::raw('SUM(CASE WHEN idt_transfers.transfer_from = 1570 THEN idt_transfers.receiver_total_weight ELSE 0 END) as received_weight_1570')
            )
            ->first();

        return view('sausage.dashboard', compact('title', 'total_tonnage', 'total_entries', 'highest_product', 'lowest_product', 'wrong_entries', 'transfers'));
    }

    public function productionEntries($filter = null)
    {
        $title = "Todays-Entries";

        if (!$filter) {
            # no filter
            $entries = DB::table('sausage_entries')
                ->whereDate('sausage_entries.created_at', today())
                ->leftJoin('items', 'sausage_entries.barcode', '=', 'items.barcode')
                ->select('sausage_entries.barcode', 'items.code', 'items.description', DB::raw('COUNT(sausage_entries.barcode) as total_count'), 'items.qty_per_unit_of_measure')
                ->groupBy('sausage_entries.barcode', 'items.code', 'items.description', 'items.qty_per_unit_of_measure')
                ->orderBy('total_count', 'DESC')
                ->get();
        } elseif ($filter == 'highest-product') {
            $entries = DB::table('sausage_entries')
                ->leftJoin('items', 'sausage_entries.barcode', '=', 'items.barcode')
                ->whereDate('sausage_entries.created_at', today())
                ->where('items.code', '!=', null)
                ->select('sausage_entries.barcode', 'items.code', 'items.description', DB::raw('COUNT(sausage_entries.barcode) as total_count'), 'items.qty_per_unit_of_measure')
                ->groupBy('sausage_entries.barcode', 'items.code', 'items.description', 'items.qty_per_unit_of_measure')
                ->orderBy('total_count', 'DESC')
                ->limit(1)
                ->get();
        } elseif ($filter == 'lowest-product') {
            $entries = DB::table('sausage_entries')
                ->leftJoin('items', 'sausage_entries.barcode', '=', 'items.barcode')
                ->whereDate('sausage_entries.created_at', today())
                ->where('items.code', '!=', null)
                ->select('sausage_entries.barcode', 'items.code', 'items.description', DB::raw('COUNT(sausage_entries.barcode) as total_count'), 'items.qty_per_unit_of_measure')
                ->groupBy('sausage_entries.barcode', 'items.code', 'items.description', 'items.qty_per_unit_of_measure')
                ->orderBy('total_count', 'ASC')
                ->limit(1)
                ->get();
        } elseif ($filter == 'probable-wrong-entries') {
            $entries = DB::table('sausage_entries')
                ->leftJoin('items', 'sausage_entries.barcode', '=', 'items.barcode')
                ->whereDate('sausage_entries.created_at', today())
                ->where('items.code', null)
                ->select('sausage_entries.barcode', 'items.code', 'items.description', DB::raw('COUNT(sausage_entries.barcode) as total_count'), 'items.qty_per_unit_of_measure')
                ->groupBy('sausage_entries.barcode', 'items.code', 'items.description', 'items.qty_per_unit_of_measure')
                ->orderBy('total_count', 'DESC')
                ->get();
        }

        return view('sausage.entries', compact('entries', 'title', 'filter'));
    }

    public function exportSausageEntries(Request $request)
    {
        $from_date = Carbon::parse($request->from_date);
        $to_date = Carbon::parse($request->to_date);

        $entries = DB::table('sausage_entries')
            ->whereDate('sausage_entries.created_at', '>=', $from_date)
            ->whereDate('sausage_entries.created_at', '<=', $to_date)
            ->leftJoin('items', 'sausage_entries.barcode', '=', 'items.barcode')
            ->select('sausage_entries.barcode', 'items.code', 'items.description', DB::raw('COUNT(sausage_entries.barcode) as total_count'), 'items.qty_per_unit_of_measure', DB::raw('COUNT(sausage_entries.barcode) * items.qty_per_unit_of_measure  as total_tonnage'))
            ->groupBy('sausage_entries.barcode', 'items.code', 'items.description', 'items.qty_per_unit_of_measure')
            ->orderBy('total_count', 'DESC')
            ->get();

        return Excel::download(new SausageEntriesExport($entries), 'SausageScannersEntriesHistoryFor-' . $request->from_date . ' to ' . $request->to_date . '.xlsx');
    }

    public function itemsList()
    {
        $title = "Items-List";

        $items = Cache::remember('items_list', now()->addHours(10), function () {
            return DB::table('items')
                ->get();
        });

        return view('sausage.items', compact('title', 'items'));
    }

    public function lastInsert()
    {
        $res = '';

        $last = DB::table('sausage_entries')
            ->whereDate('created_at', today())
            ->select('origin_timestamp', 'scanner_ip', 'barcode')
            ->orderByDesc('id')
            ->limit(1)
            ->get()->toArray();

        if (!empty($last)) {
            $origin = $last[0]->origin_timestamp;
            $scanner = $last[0]->scanner_ip;
            $barcode = $last[0]->barcode;

            $res = $origin . ' ' . $scanner . ' ' . $barcode;
        }
        return response($res);
    }

    public function insertBarcodes(Request $request)
    {
        try {
            //saving...
            foreach ($request->request_data as $el) {
                // foreach (array_column($request->request_data, 500) as $el) {
                $el2 = explode(" ", $el);

                $entries = SausageEntry::upsert([
                    [
                        'origin_timestamp' => $el2[0],
                        'scanner_ip' => $el2[1],
                        'barcode' => $el2[2],
                    ],
                ], ['origin_timestamp', 'scanner_ip', 'barcode'], ['occurrences' => DB::raw('occurrences+1')]);
            }

            return response()->json([
                'success' => true,
                'message' => 'action successful'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ]);
        }
    }

    public function getIdt(Request $request, Helpers $helpers, $filter = null)
    {
        // dd('dgfhg');

        if($filter == 'highcare') {
            return redirect()->route('list_issued_idt', ['from_location' => '2055', 'to_location' => '2500']);
        } 
        
        $title = "IDT";

        $filter = '';

        $items = Cache::remember('items_list_sausage', now()->addHours(10), function () {
            return DB::table('items')
                ->where('blocked', '!=', 1)
                ->select('code', 'barcode', 'description', 'qty_per_unit_of_measure', 'unit_count_per_crate')
                ->get();
        });

        $transfer_lines = DB::table('idt_transfers')
            ->where('idt_transfers.transfer_from', '2055')
            ->leftJoin('items', 'idt_transfers.product_code', '=', 'items.code')
            ->leftJoin('users', 'idt_transfers.received_by', '=', 'users.id')
            ->select('idt_transfers.*', 'items.description as product', 'items.qty_per_unit_of_measure', 'items.unit_count_per_crate', 'users.username')
            ->when($request->filled('plan'), fn($q) => $q->where(fn($w) => $w
                ->whereIn('idt_transfers.id', DB::table('packing_plan_transfers')->where('plan_no', $request->input('plan'))->select('transfer_id'))
                ->orWhereIn('idt_transfers.id', DB::table('combined_order_weighings as cw')->join('combined_orders as co', 'co.id', '=', 'cw.order_id')
                    ->where('co.plan_no', $request->input('plan'))->where('cw.role', 'output')->select('cw.idt_transfer_id'))),
                fn($q) => $q->whereDate('idt_transfers.created_at', today()))
            ->orderBy('idt_transfers.created_at', 'DESC')
            ->get();

        $packingContext = null;
        $request->validate(['workdate' => 'nullable|date_format:Y-m-d', 'batch_status' => 'nullable|in:all,pending_receipt,ready_for_packing,in_progress,completed,cancelled', 'packing_group' => 'nullable|string|max:64']);
        $packingWorkdate = $request->has('workdate') ? $request->input('workdate') : today()->toDateString();
        $batchStatus = $request->input('batch_status', 'ready_for_packing');
        $stuffingQueue = (new \App\Services\Combined\PackingTransferCapture())->queue($packingWorkdate);
        $queueStats = $stuffingQueue->flatMap(fn($c) => $c['incoming'])->countBy('packing_state');
        $packingLinked = $stuffingQueue->map(function ($c) use ($request, $batchStatus) {
            $c['incoming'] = $c['incoming']->filter(fn($o) => $o->linked && (!$request->has('batch_status') || $batchStatus === 'all' || $o->packing_state === $batchStatus))->values();
            return $c;
        })->filter(fn($c) => $c['incoming']->isNotEmpty())->values();
        $stuffingQueue = $stuffingQueue->map(function ($c) use ($batchStatus) {
            $c['incoming'] = $c['incoming']->filter(fn($o) => !$o->linked && ($batchStatus === 'all' || $o->packing_state === $batchStatus))->values();
            return $c;
        })->filter(fn($c) => $c['incoming']->isNotEmpty())->values();
        if ($request->filled('plan')) {
            $request->validate(['plan' => 'required|string|max:50', 'incoming' => 'nullable|array', 'incoming.*' => 'string|max:60']);
            $packingContext = (new \App\Services\Combined\PackingTransferCapture())->context($request->plan, $request->input('incoming', []), $request->input('packing_group'));
            $packingWorkdate = substr($packingContext['plan']->plan_date, 0, 10);
            $items = $items->where('code', $packingContext['plan']->item_no);
            $title = 'Planned Packing Transfer';
        }
        return view('sausage.idt', compact('title', 'filter', 'transfer_lines', 'items', 'helpers', 'packingContext', 'stuffingQueue', 'queueStats', 'batchStatus', 'packingLinked', 'packingWorkdate'));
    }

    public function getItemDetails(Request $request)
    {
        $item = DB::table('items')
            ->where('code', $request->product_code)
            ->select('qty_per_unit_of_measure', 'unit_count_per_crate')
            ->first();

        return response()->json($item);
    }

    public function getTransferToLocations(Request $request)
    {
        $data = Cache::remember('chillers', now()->addHours(12), function () {
            return DB::table('chillers')
                ->select('chillers.chiller_code', 'chillers.location_code', 'chillers.description')
                ->get();
        });

        return response()->json($data);
    }

    public function validateUser(Request $request, Helpers $helpers)
    {
        $request_data = [
            "username" => $request->username,
            "password" => $request->password,
        ];

        // return response()->json($request->all());

        $post_data = json_encode($request_data);

        $result = $helpers->validateLogin($post_data);

        return response()->json($result);
    }

    public function checkUserRights(Request $request)
    {
        $status = 0;

        $result = DB::table('transfer_user_rights')
            ->where('username', $request->username)
            ->where('location_code', $request->location_code)
            ->first();

        if ($result != null) {
            #exists
            $status = 1;
        }

        return response()->json($status);
    }

    private function getLocationCode($export_status, $location_code)
    {
        $location = $location_code;

        if ($export_status == 1) {
            $location = 3600;
        } elseif ($export_status == 3035) {
            $location = 3035;
        }

        return $location;
    }

    public function saveTransfer(Request $request, Helpers $helpers)
    {
        if (!$request->filled('plan_no')) {
            $batch = (string) $request->input('batch', '').(string) $request->input('batch_no', '');
            $existing = DB::table('upstream_orders')->where('process', 'Stuffing')->where('batch_no', $batch)->where('input_kg', '>', 0)->first();
            $kind = 'local';
            if (!$existing) {
                $existing = DB::table('combined_orders')->where('batch_no', $batch)->where('item_no', $request->input('product'))->first();
                $kind = 'combined';
            }
            if ($existing) {
                $link = \App\Services\Combined\OrderLinks::find('stuffing_to_packing', $kind, $existing->id);
                $selection = $link ? ['plan' => $existing->plan_no, 'packing_group' => $link->forward_group]
                    : ['plan' => $existing->plan_no, 'incoming' => [$kind.':'.$existing->id]];
                return redirect()->route('sausage_idt', $selection)
                    ->with('packing_saved', 'This batch belongs to an existing production order. Capture its transfer using the linked order.');
            }
        }
        if ($request->filled('plan_no')) {
            $data = $request->validate([
                'plan_no' => 'required|string|max:50', 'incoming' => 'required|array|min:1|max:10', 'incoming.*' => 'required|string|distinct|max:60',
                'chiller_code' => 'required|string|max:50', 'for_export' => 'required|in:0,1',
                'total_crates' => 'required|integer|min:1', 'full_crates' => 'required|integer|min:0|lte:total_crates',
                'incomplete_pieces' => 'nullable|integer|min:0', 'unit_crate_count' => 'nullable|integer|min:1',
                'desc' => 'nullable|required_if:for_export,1|string|max:100', 'order_no' => 'nullable|required_if:for_export,1|string|max:50',
                'more_transfers' => 'nullable|boolean',
                'shift' => 'nullable|in:'.implode(',', array_keys(config('combined.shifts'))),
                'packing_group' => 'nullable|string|max:64',
            ]);
            $result = (new \App\Services\Combined\PackingTransferCapture())->save($data, Auth::id());
            if ($result['combined'] && $result['combined']->status === 'closed') {
                app(CombinedOrders::class)->send($result['combined'], Auth::user()->username ?? null);
            }
            $next = $result['completed'] ? ['workdate' => DB::table('bc_plan_orders')->where('plan_no', $data['plan_no'])->value('plan_date'), 'linked_group' => $result['packing_group']]
                : ['plan' => $data['plan_no'], 'incoming' => $data['incoming'], 'packing_group' => $result['packing_group']];
            return redirect()->route('sausage_idt', $next)->with('packing_saved',
                $result['completed'] ? 'Transfer saved. Selected incoming stuffing orders completed.' : 'Transfer saved. Selected stuffing orders remain open for more transfers.');
        }
        // dd($request->all());
        $validator = Validator::make($request->all(), [
            'crates_valid' => 'required|boolean',
            'shift' => 'nullable|in:'.implode(',', array_keys(config('combined.shifts'))),
        ]);

        if ($validator->fails()) {
            # failed validation
            $messages = $validator->errors();
            foreach ($messages->all() as $message) {
                Toastr::error($message, 'Error!');
            }
            return back();
        }

        $stuffing_batch_no = trim((string) $request->stuffing_batch_no);

        if ($stuffing_batch_no !== '') {
            $error = $this->validateStuffingBatch($stuffing_batch_no, (float) $request->weight);

            if ($error) {
                Toastr::error($error, 'Error!');
                return back()->withInput();
            }
        }

        $combined = null;

        try {
            DB::transaction(function () use ($request, $stuffing_batch_no, &$combined) {
                $batchNo = $request->batch . $request->batch_no;
                $transferId = DB::table('idt_transfers')->insertGetId([
                    'filter1' => $stuffing_batch_no !== '' ? $stuffing_batch_no : 0,
                    'shift' => $request->input('shift'),
                    'product_code' => $request->product,
                    'location_code' => $this->getLocationCode($request->for_export, $request->location_code),
                    'chiller_code' => $request->chiller_code,
                    'total_crates' => $request->total_crates,
                    'full_crates' => $request->full_crates,
                    'incomplete_crate_pieces' => $request->incomplete_pieces,
                    'total_pieces' => $request->pieces,
                    'total_weight' => $request->weight,
                    'transfer_type' => $request->for_export,
                    'transfer_from' => '2055',
                    'description' => $request->desc,
                    'order_no' => $request->order_no,
                    'batch_no' => $batchNo,
                    'user_id' => Auth::id(),
                ]);

                // Combined orders: the transfer of a stuffed batch is the output of its order.
                $orders = app(CombinedOrders::class);
                $location = (string) $this->getLocationCode($request->for_export, $request->location_code);
                $toDispatch = in_array($location, config('combined.dispatch_locations'), true);
                $order = $toDispatch ? $orders->forDispatch($batchNo, $request->product) : null;
                if ($order) {
                    $combined = $orders->linkOutput($order->id, $transferId, !$request->boolean('more_transfers'),
                        CombinedOrders::currentShift(), Auth::id());

                    return;
                }
                if ($toDispatch && $orders->forDispatch($batchNo, $request->product, 'closed')) {
                    Toastr::warning("Batch {$batchNo} is already closed: this transfer is not on its production order. Tell the supervisor.", 'Combined orders');
                }

                $packingLine = DB::table('generated_production_orders')
                    ->where('batch_no', $batchNo)
                    ->where('line_no', 1000)
                    ->where('line_type', 'output')
                    ->where('item_no', $request->product)
                    ->where('process', 'Packing')
                    ->where('published', 0)
                    ->where('batch_linked', false)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->first(['id', 'production_order_no', 'recipe']);

                if (!$packingLine) {
                    Log::info('No eligible Packing output line found for IDT batch linking.', [
                        'idt_transfer_id' => $transferId,
                        'batch_no' => $batchNo,
                        'item_no' => $request->product,
                    ]);

                    return;
                }

                $updated = DB::table('generated_production_orders')
                    ->where('id', $packingLine->id)
                    ->where('published', 0)
                    ->where('batch_linked', false)
                    ->update([
                        'quantity' => $request->weight,
                        'batch_linked' => true,
                        'updated_at' => now(),
                    ]);

                if ($updated === 1) {
                    $packingLine = DB::table('generated_production_orders')
                        ->where('id', $packingLine->id)
                        ->first(['id', 'production_order_no', 'recipe', 'quantity']);

                    if (!$packingLine) {
                        throw new \RuntimeException('The updated Packing output line could not be found.');
                    }

                    $this->updatePackingMaterials($packingLine, $batchNo, $request->product);

                    DB::table('idt_transfers')
                        ->where('id', $transferId)
                        ->update([
                            'batch_linked' => true,
                            'updated_at' => now(),
                        ]);
                }
            });

            Toastr::success('IDT Transfer recorded successfully', 'Success');
            if ($combined && $combined->status === 'closed') {
                Toastr::success("Order {$combined->order_no} closed. " . app(CombinedOrders::class)->send($combined, Auth::user()->username ?? null), 'Combined orders');
            }
            return redirect()
                ->back();
        } catch (\Exception $e) {
            Log::error('Failed to save sausage IDT transfer.', ['error' => $e->getMessage()]);
            Toastr::error($e->getMessage(), 'Error!');
            return back()
                ->withInput();
        }
    }

    private function updatePackingMaterials($packingLine, string $batchNo, string $product): void
    {
        $materials = DB::table('generated_production_orders')
            ->where('production_order_no', $packingLine->production_order_no)
            ->where('batch_no', $batchNo)
            ->where('process', 'Packing')
            ->where('line_type', 'consumption')
            ->where('item_no', 'like', 'H%')
            ->lockForUpdate()
            ->get(['id', 'item_no', 'published']);

        if ($materials->isEmpty()) {
            return;
        }

        if ($materials->contains(function ($line) { return (int) $line->published !== 0; })) {
            throw new \RuntimeException('Cannot update packing materials because the production order contains published material lines.');
        }

        $outputQty = $packingLine->quantity;
        if (!is_numeric($outputQty) || !is_finite((float) $outputQty) || (float) $outputQty < 0) {
            throw new \RuntimeException('A valid non-negative output weight is required to update packing materials.');
        }

        $recipeLines = DB::table(config('recipes.draft_table', 'recipe_data_draft'))
            ->where('process', 'Packing')
            ->where('output_item', $product)
            ->where('recipe', $packingLine->recipe)
            ->get(['input_item', 'input_item_qt_per'])
            ->groupBy('input_item');

        $baseItems = $recipeLines->filter(function ($lines, $item) {
            return strpos($item, 'G') === 0;
        });

        if ($baseItems->count() !== 1) {
            throw new \RuntimeException("Packing recipe {$packingLine->recipe} must have exactly one G base item.");
        }

        $baseQty = $this->packingRecipeQuantity($baseItems->first(), $packingLine->recipe);
        if ($baseQty <= 0) {
            throw new \RuntimeException("Packing recipe {$packingLine->recipe} must have a positive G base quantity.");
        }

        $updates = [];
        foreach ($materials as $material) {
            $lines = $recipeLines->get($material->item_no);
            if (!$lines) {
                throw new \RuntimeException("Packing recipe {$packingLine->recipe} has no quantity for {$material->item_no}.");
            }

            $materialQty = $this->packingRecipeQuantity($lines, $packingLine->recipe);
            $updates[$material->id] = round((float) $outputQty * $materialQty / $baseQty, 5);
        }

        foreach ($updates as $id => $quantity) {
            DB::table('generated_production_orders')->where('id', $id)->update([
                'quantity' => $quantity,
                'updated_at' => now(),
            ]);
        }
    }

    private function packingRecipeQuantity($lines, $recipe): float
    {
        $quantities = $lines->pluck('input_item_qt_per');
        foreach ($quantities as $quantity) {
            if (!is_numeric($quantity) || !is_finite((float) $quantity) || (float) $quantity < 0) {
                throw new \RuntimeException("Packing recipe {$recipe} has an invalid quantity for {$lines->first()->input_item}.");
            }
        }

        $distinct = $quantities->map(function ($quantity) { return (float) $quantity; })->unique();
        if ($distinct->count() !== 1) {
            throw new \RuntimeException("Packing recipe {$recipe} has conflicting quantities for {$lines->first()->input_item}.");
        }

        return $distinct->first();
    }

    /**
     * Input = net stuffing weight recorded for the batch; output = sausage IDT
     * weights already saved against it (held in idt_transfers.filter1).
     */
    private function stuffingBatchSummary(string $batchNo): array
    {
        $itemCodes = $this->stuffingItems()->pluck('item_code')->toArray();

        $input = (float) DB::table('idt_transfers')
            ->whereIn('product_code', $itemCodes)
            ->where('batch_no', $batchNo)
            ->sum('total_weight');

        $output = (float) DB::table('idt_transfers')
            ->where('filter1', $batchNo)
            ->sum('total_weight');

        return [
            'input' => round($input, 2),
            'output' => round($output, 2),
            'tolerance' => (float) config('production_orders.stuffing_batch_tolerance_kgs', 0.5),
        ];
    }

    public function stuffingBatchSummaryAxios(Request $request)
    {
        return response()->json($this->stuffingBatchSummary(trim((string) $request->batch_no)));
    }

    /**
     * Returns an error message, or null when the saved outputs plus this weight
     * stay within the stuffing input plus the configured tolerance.
     */
    private function validateStuffingBatch(string $batchNo, float $weight): ?string
    {
        $summary = $this->stuffingBatchSummary($batchNo);

        if ($summary['input'] <= 0) {
            return "No stuffing weights found for stuffing batch {$batchNo}.";
        }

        $output = $summary['output'] + $weight;

        if ($output > $summary['input'] + $summary['tolerance']) {
            return sprintf(
                'Stuffing batch %s: output %.2f kgs exceeds input %.2f kgs by more than the allowed %.2f kgs.',
                $batchNo, $output, $summary['input'], $summary['tolerance']
            );
        }

        return null;
    }
    public function editIdtIssue(Request $request, Helpers $helpers)
    {
        if (DB::table('packing_plan_transfers')->where('transfer_id', $request->item_id)->exists()
            || DB::table('chopping_stuffing_receipts')->where('idt_transfer_id', $request->item_id)->exists()
            || DB::table('combined_order_weighings')->where('idt_transfer_id', $request->item_id)->exists()) {
            Toastr::error('This IDT is linked to a production order and cannot be reassigned in this window.', 'Linked order');
            return back();
        }
        if (CombinedOrders::owns((int) $request->item_id)) {
            Toastr::error('This transfer is on a combined production order, so it cannot be edited here. Tell the supervisor.', 'Error!');
            return back();
        }

        try {
            $location_code = '3535';

            if ($request->for_export_edit == 1) {
                # export...
                $location_code = '3600';
            }

            DB::transaction(function () use ($request, $helpers, $location_code) {
                //update idt issue
                DB::table('idt_transfers')->where('id', $request->item_id)
                    ->update([
                        'description' => $request->product,
                        'transfer_type' => $request->for_export_edit,
                        'location_code' => $location_code,
                        'batch_no' => $request->batch . $request->batch_no_edit,
                        'total_pieces' => (int)$request->pieces_edit,
                        'total_weight' => $request->weight_edit,
                        'edited' => 1,
                    ]);

                //insert change logs
                DB::table('idt_changelogs')->insert([
                    'table_name' => 'idt_transfers',
                    'item_id' => $request->item_id,
                    'changed_by' => Auth::id(),
                    'total_pieces' => (int)$request->pieces_edit,
                    'total_weight' => $request->weight_edit,
                    'previous_pieces' => (int)$request->old_pieces,
                    'previous_weight' => $request->old_weight,
                ]);
            });

            Toastr::success('IDT Transfer Updated successfully', 'Success');
            return redirect()
                ->back();
        } catch (\Exception $e) {
            Toastr::error($e->getMessage(), 'Error!');
            return back();
        }
    }

    public function idtReport(Helpers $helpers, $filter = null)
    {
        $title = "IDT-Report";

        $items = Cache::remember('items_list', now()->addHours(10), function () {
            return DB::table('items')
                ->select('code', 'barcode', 'description', 'qty_per_unit_of_measure', 'unit_count_per_crate')
                ->get();
        });

        $transfer_lines = DB::table('idt_transfers')
            ->whereIn('idt_transfers.transfer_from', ['1570', '2055'])
            ->leftJoin('items', 'idt_transfers.product_code', '=', 'items.code')
            ->leftJoin('template_lines', function ($join) {
                $join->on('idt_transfers.product_code', '=', 'template_lines.item_code')
                     ->where('template_lines.type', '=', 'Output');
            })
            ->leftJoin('products', 'idt_transfers.product_code', '=', 'products.code')
            ->leftJoin('users', 'idt_transfers.received_by', '=', 'users.id')
            ->select('idt_transfers.*', 'template_lines.description as template_output','items.description as product', 'products.description as product2', 'items.qty_per_unit_of_measure', 'items.unit_count_per_crate', 'users.username')
            ->when($filter == 'today', function ($q) {
                $q->whereDate('idt_transfers.created_at', today()); // today only
            })
            ->when($filter == 'history', function ($q) {
                $q->whereDate('idt_transfers.created_at', '>=', today()->subDays(3)); // today plus last 3 days
            })
            ->orderByDesc('idt_transfers.id')
            ->get();

        return view('sausage.idt-report', compact('title', 'filter', 'transfer_lines', 'items', 'helpers'));
    }

    public function getReceiveIdt(Helpers $helpers, $filter = null)
    {
        $title = "IDT-Receive";

        $configs = Cache::remember('sausage_configs', now()->addMinutes(120), function () {
            return DB::table('scale_configs')
                ->where('section', 'sausage')
                ->where('scale', 'Sausage')
                ->select('scale', 'tareweight', 'comport')
                ->get()->toArray();
        });

        $transfer_lines = DB::table('idt_transfers')
            ->leftJoin('items', 'idt_transfers.product_code', '=', 'items.code')
            ->leftJoin('products', 'idt_transfers.product_code', '=', 'products.code')
            ->leftJoin('users', 'idt_transfers.user_id', '=', 'users.id')
            ->select('idt_transfers.*', 'items.description as product', 'products.description as product2', 'items.qty_per_unit_of_measure', 'items.unit_count_per_crate', 'users.username')
            ->whereDate('idt_transfers.created_at', '>=', today()->subDays(2))
            ->where('idt_transfers.transfer_from', '1570')
            ->where('idt_transfers.location_code', '2055') // sausage
            ->where('idt_transfers.received_by', '=', null)
            ->where('idt_transfers.total_weight', '>', '0.0') // not cancelled
            ->orderByDesc('idt_transfers.id')
            ->get();

        return view('sausage.idt-receive', compact('title', 'transfer_lines', 'configs', 'helpers'));
    }

    public function updateReceiveIdt(Request $request, Helpers $helpers)
    {
        $transfer = DB::table('idt_transfers')
            ->where('id', $request->item_id)
            ->first();

        try {
            // try update
            DB::table('idt_transfers')
                ->where('id', $request->item_id)
                ->update([
                    'receiver_total_pieces' => $request->f_no_of_pieces,
                    'receiver_total_weight' => $request->net,
                    'received_by' => Auth::id(),
                    'with_variance' => $request->valid_match,
                    'updated_at' => now(),
                ]);

            $data = [
                'product_code' => $transfer->product_code,
                'transfer_from_location' => $transfer->transfer_from,
                'transfer_to_location' => $transfer->location_code,
                'receiver_total_pieces' => $request->f_no_of_pieces ?? 0,
                'receiver_total_weight' => $request->net,
                'received_by' => Auth::id(),
                'production_date' => $transfer->production_date,
                'with_variance' => $request->valid_match,
                'timestamp' => now()->toDateTimeString(),
                'id' => $request->item_id
            ];

            // Publish data to RabbitMQ
            //$helpers->publishToQueue($data, 'production_data_transfer.bc');

            Toastr::success('IDT Transfer received successfully', 'Success');
            return redirect()
                ->back();
        } catch (\Exception $e) {
            Toastr::error($e->getMessage(), 'Error!');
            $helpers->CustomErrorlogger($e->getMessage(),  __FUNCTION__);
            return back()
                ->withInput();
        }
    }

    public function getBatchNoAxios(Request $request, Helpers $helpers)
    {
        $data = $helpers->generateIdtBatch($request->production_date);

        return response()->json($data);
    }

    public function perBatchReport($filter = null)
    {
        $title = 'Batches Report';

        $per_batch = DB::table('idt_transfers')
            ->where('idt_transfers.transfer_from', '2055')
            ->leftJoin('items', 'idt_transfers.product_code', '=', 'items.code')
            ->select('idt_transfers.batch_no', DB::raw('SUM(idt_transfers.total_pieces) AS pieces'), DB::raw('SUM(idt_transfers.total_weight) as weight'))
            ->groupBy('idt_transfers.batch_no')
            ->when($filter == null, function ($q) {
                $q->whereDate('idt_transfers.created_at', today()); // today
            })
            ->orderBy('idt_transfers.batch_no', 'DESC')
            ->get();

        return view('sausage.per-batch-report', compact('title', 'per_batch', 'filter'));
    }

    public function stuffingWeights(Request $request, Helpers $helpers)
    {
        $title = 'Stuffing weights';
        $data = $request->validate(['workdate' => 'nullable|date_format:Y-m-d', 'chopping_run' => 'nullable|integer',
            'targets' => 'nullable|array', 'targets.*' => 'string|max:60']);
        $workdate = $data['workdate'] ?? today()->toDateString();
        $handoff = new \App\Services\Combined\ChoppingHandoff();
        // The normal entry point also shows ready runs for other workdates, clearly labelled.
        $choppingSources = $handoff->sources($request->filled('workdate') ? $workdate : null);
        $linkedChopping = $handoff->linked($request->filled('workdate') ? $workdate : null);
        $receiptContext = null;
        if ($request->filled('chopping_run')) {
            $source = $handoff->sources(null, false)->firstWhere('run_row_id', $request->integer('chopping_run'));
            abort_unless($source, 404, 'Completed chopping run not found.');
            $workdate = substr($source->workdate, 0, 10);
            $keys = $data['targets'] ?? ($source->linked ? [] : $source->targets->filter(fn($o) => !$o->received_once && in_array($o->status, ['planned', 'in_progress']))->pluck('key')->all());
            $selected = $source->targets->whereIn('key', $keys)->values();
            abort_unless($selected->count() === count(array_unique($keys)), 422, 'Select batch IDs belonging to this run.');
            $receiptContext = ['source' => $source, 'targets' => $source->targets, 'selected' => $selected,
                'plan' => DB::table('bc_plan_orders')->where('plan_no', $source->plan_no)->first()];
        }

        $items = $this->stuffingItems();

        $itemCodes = $items->pluck('item_code')->toArray();

        // Packed (Packing process) items each stuffing item ends up as, keyed by the
        // stuffing item. Each option carries the recipe path that leads to it.
        $recipe_outputs = $this->cachedPackingRoutes();

        $configs = Cache::remember('stuffing_weigh_configs', now()->addMinutes(120), function () {
            return DB::table('scale_configs')
                ->where('section', 'stuffing')
                ->first();
        });

        $stuffing_transfers = DB::table('idt_transfers')
            ->select('idt_transfers.*', 'users.username')
            ->whereIn('idt_transfers.product_code', $itemCodes)
            ->leftJoin('users', 'users.id', '=', 'idt_transfers.received_by')
            ->orderBy('idt_transfers.created_at', 'DESC')
            ->whereDate('idt_transfers.created_at', '>=', today()->subDays(2))
            ->get();

        // One flat list rather than a block per order: the panel is a DataTable that
        // filters and re-sorts on any column, so the rows only need a stable
        // sequence - newest weighing first, then the order's steps and lines in the
        // sequence they are produced in.
        $generated_orders = DB::table('generated_production_orders')
            ->leftJoin('users', 'users.id', '=', 'generated_production_orders.user_id')
            ->leftJoin('items', 'items.code', '=', 'generated_production_orders.item_no')
            ->select('generated_production_orders.*', 'users.username', 'items.description as item_description')
            ->whereDate('generated_production_orders.created_at', '>=', today()->subDays(2))
            ->orderByDesc('generated_production_orders.idt_transfer_id')
            ->orderBy('generated_production_orders.step')
            ->orderBy('generated_production_orders.line_no')
            ->get();

        // Filter options for the export form, taken from what has actually been
        // generated so the dropdowns never offer an empty selection.
        $generated_packed_items = DB::table('generated_production_orders')
            ->leftJoin('items', 'items.code', '=', 'generated_production_orders.packed_item')
            ->select('generated_production_orders.packed_item', 'items.description')
            ->whereNotNull('generated_production_orders.packed_item')
            ->distinct()
            ->orderBy('generated_production_orders.packed_item')
            ->get();

        $generated_processes = DB::table('generated_production_orders')
            ->select('process')
            ->whereNotNull('process')
            ->distinct()
            ->orderBy('process')
            ->pluck('process');

        if (CombinedOrders::enabled()) {
            $items = \App\Services\Combined\EndProducts::only($items, 'item_code');
        }

        if ($receiptContext) {
            $mass = $receiptContext['source']->item_no;
            $items = collect([(object) ['item_code' => $mass, 'description' => DB::table('items')->where('code', $mass)->value('description') ?: $mass]]);
            $ids = DB::table('chopping_stuffing_receipts')->where('chopping_row_id', $receiptContext['source']->run_row_id)->pluck('idt_transfer_id');
            $stuffing_transfers = DB::table('idt_transfers')->leftJoin('users', 'users.id', '=', 'idt_transfers.received_by')
                ->whereIn('idt_transfers.id', $ids)->select('idt_transfers.*', 'users.username')->orderByDesc('idt_transfers.id')->get();
        }
        return view('sausage.stuffing', compact('title','items', 'configs', 'stuffing_transfers', 'recipe_outputs', 'generated_orders', 'generated_packed_items', 'generated_processes', 'helpers', 'workdate', 'choppingSources', 'receiptContext', 'linkedChopping'));
    }

    /**
     * Cumulative stuffing weights per product code for the last 7 days by default;
     * the export modal on this page re-runs the same totals over a chosen date range.
     */
    public function stuffingWeightsHistory()
    {
        $title = 'Stuffing Weights History';
        $items = $this->stuffingItems();
        $itemCodes = $items->pluck('item_code')->toArray();

        $from_date = today()->subDays(6);
        $to_date = today();

        $summary = DB::table('idt_transfers')
            ->whereIn('product_code', $itemCodes)
            ->whereDate('created_at', '>=', $from_date)
            ->whereDate('created_at', '<=', $to_date)
            ->select(
                'product_code',
                DB::raw('COUNT(*) as entries'),
                DB::raw('SUM(total_weight) as total_weight')
            )
            ->groupBy('product_code')
            ->orderBy('product_code')
            ->get()
            ->map(function ($row) use ($items) {
                $row->description = optional($items->firstWhere('item_code', $row->product_code))->description;
                return $row;
            });

        return view('sausage.stuffing-history', compact('title', 'summary', 'from_date', 'to_date'));
    }

    public function exportStuffingWeightsHistory(Request $request)
    {
        $items = $this->stuffingItems();
        $itemCodes = $items->pluck('item_code')->toArray();

        $from_date = Carbon::parse($request->from_date);
        $to_date = Carbon::parse($request->to_date);
        $ext = '.xlsx';

        $lines = DB::table('idt_transfers as a')
            ->whereIn('a.product_code', $itemCodes)
            ->whereDate('a.created_at', '>=', $from_date)
            ->whereDate('a.created_at', '<=', $to_date)
            ->select(
                'a.id as Sno',
                'a.product_code',
                'a.total_weight',
                'a.batch_no',
                'a.created_at'
            )
            ->orderBy('a.created_at')
            ->orderBy('a.id')
            ->get()
            ->map(function ($row) use ($items) {
                return [
                    $row->Sno,
                    $row->product_code,
                    optional($items->firstWhere('item_code', $row->product_code))->description,
                    $row->total_weight,
                    $row->batch_no,
                    $row->created_at,
                ];
            });

        return Excel::download(new StuffingWeightsHistoryExport($lines), "Stuffing Weights History from- {$request->from_date} to {$request->to_date}$ext");
    }

    public function exportGeneratedProductionOrders(Request $request)
    {
        $from_date = Carbon::parse($request->from_date);
        $to_date = Carbon::parse($request->to_date);
        $ext = '.xlsx';

        $entries = DB::table('generated_production_orders')
            ->leftJoin('items', 'items.code', '=', 'generated_production_orders.item_no')
            ->leftJoin('users', 'users.id', '=', 'generated_production_orders.user_id')
            ->whereDate('generated_production_orders.created_at', '>=', $from_date)
            ->whereDate('generated_production_orders.created_at', '<=', $to_date)
            // Each narrowing filter is skipped when left at 'all', so a bare date
            // range still exports everything. filled() rather than a truthy check,
            // so 'Pending' (published = '0') is not silently dropped.
            ->when($request->filled('packed_item') && $request->packed_item != 'all', function ($q) use ($request) {
                $q->where('generated_production_orders.packed_item', $request->packed_item);
            })
            ->when($request->filled('process') && $request->process != 'all', function ($q) use ($request) {
                $q->where('generated_production_orders.process', $request->process);
            })
            ->when($request->filled('line_type') && $request->line_type != 'all', function ($q) use ($request) {
                $q->where('generated_production_orders.line_type', $request->line_type);
            })
            ->when($request->filled('published') && $request->published != 'all', function ($q) use ($request) {
                $q->where('generated_production_orders.published', $request->published);
            })
            ->when($request->batch_no, function ($q) use ($request) {
                $q->where('generated_production_orders.batch_no', 'like', '%' . $request->batch_no . '%');
            })
            ->select('generated_production_orders.production_order_no', 'generated_production_orders.transaction_date', 'generated_production_orders.line_no', 'generated_production_orders.line_type', 'generated_production_orders.item_no', 'items.description as item_description', 'generated_production_orders.quantity', 'generated_production_orders.uom', 'generated_production_orders.location_code', 'generated_production_orders.bin_code', 'generated_production_orders.routing', 'generated_production_orders.process', 'generated_production_orders.recipe', 'generated_production_orders.step', 'generated_production_orders.external_document_no', 'generated_production_orders.batch_no', 'generated_production_orders.weighed_item', 'generated_production_orders.packed_item', 'generated_production_orders.net_weight', 'generated_production_orders.idt_transfer_id', DB::raw("(CASE WHEN generated_production_orders.published = '1' THEN 'Yes' ELSE 'No' END) AS published"), 'users.username as generated_by', 'generated_production_orders.created_at')
            ->orderBy('generated_production_orders.production_order_no', 'ASC')
            ->orderBy('generated_production_orders.line_no', 'ASC')
            ->get();

        return Excel::download(new GeneratedProductionOrdersExport($entries), "GeneratedProductionOrders from- {$request->from_date} to {$request->to_date} $ext");
    }

    private function stuffingItems()
    {
        return Cache::remember('stuffing_products', now()->addHours(10), function () {
            $items = DB::table('template_lines')
                ->where('type', 'Output')
                ->where('description', 'like', 'mix for%')
                ->select('item_code', 'description')
                ->get();

            $special_product = DB::table('products')
                ->where('code', 'G4470')
                ->select('code as item_code', 'description')
                ->first();

            if ($special_product) {
                $items->push($special_product);
            }

            return $items;
        });
    }

    private function cachedPackingRoutes()
    {
        $itemCodes = $this->stuffingItems()->pluck('item_code')->toArray();
        $recipeTable = $this->recipeTable();

        return Cache::remember('stuffing_packing_outputs:' . $recipeTable, now()->addHours(10), function () use ($itemCodes) {
            return $this->packingRoutesFor($itemCodes);
        });
    }

    public function packingRoutes()
    {
        return $this->cachedPackingRoutes();
    }

    /**
     * The recipe table these routes and orders are built from - live RecipeData,
     * or the editable draft copy while the generation is being proved out. This
     * source is independent of whether generated orders are inserted into BC.
     */
    private function recipeTable(): string
    {
        return config('production_orders.recipe_table', config('recipes.table', 'RecipeData'));
    }

    /**
     * Walk the recipe graph forward from each given item until the Packing step and
     * return the packed items reachable from it, each with the route taken to get
     * there. Most items reach Packing in two steps (stuff, then pack); the ones that
     * are smoked take three.
     */
    private function packingRoutesFor(array $itemCodes, int $maxDepth = 3)
    {
        $edges = DB::table($this->recipeTable())
            ->whereNotNull('input_item')
            ->whereNotNull('output_item')
            ->select(
                'process', 'recipe', 'input_item', 'output_item',
                'input_item_qt_per', 'output_item_uom', 'output_item_location'
            )
            ->get()
            ->groupBy('input_item');

        $routes = [];

        foreach (array_unique($itemCodes) as $code) {
            $found = [];
            $queue = [[$code, []]];

            while ($queue) {
                [$item, $path] = array_shift($queue);

                if (count($path) >= $maxDepth) {
                    continue;
                }

                foreach ($edges[$item] ?? [] as $edge) {
                    // Guard against a recipe that loops back on itself
                    if ($edge->output_item === $item) {
                        continue;
                    }

                    $route = array_merge($path, [$edge]);

                    // Packing is the end of the line - don't walk past it
                    if ($edge->process === 'Packing') {
                        if (!isset($found[$edge->output_item]) || count($route) < count($found[$edge->output_item])) {
                            $found[$edge->output_item] = $route;
                        }

                        continue;
                    }

                    $queue[] = [$edge->output_item, $route];
                }
            }

            if ($found) {
                $routes[$code] = $found;
            }
        }

        $packedCodes = collect($routes)->flatMap(fn($found) => array_keys($found))->unique()->values()->toArray();

        // output_item_dec is blank or the literal string 'NULL' on many rows, so take
        // it from wherever it is populated and fall back to the item master.
        $descriptions = DB::table($this->recipeTable())
            ->whereIn('output_item', $packedCodes)
            ->whereNotNull('output_item_dec')
            ->whereNotIn('output_item_dec', ['', 'NULL'])
            ->pluck('output_item_dec', 'output_item');

        $fallbacks = DB::table('items')->whereIn('code', $packedCodes)->pluck('description', 'code')
            ->merge(DB::table('products')->whereIn('code', $packedCodes)->pluck('description', 'code'));

        return collect($routes)->map(function ($found) use ($descriptions, $fallbacks) {
            return collect($found)
                ->map(fn($route, $packedCode) => (object) [
                    'output_item' => $packedCode,
                    'output_item_dec' => $descriptions[$packedCode] ?? $fallbacks[$packedCode] ?? null,
                    'steps' => count($route),
                    'route' => array_values($route),
                ])
                ->sortBy('output_item')
                ->values();
        });
    }

    /**
     * BC keys the production order prefix off the routing, so every step of one
     * chain shares a number and differs only in this prefix - which is what the
     * existing script relies on when it turns a P20 packing order into its P19
     * stuffing counterpart.
     */
    const ROUTING_PREFIXES = [
        'Stuffing-2055'     => 'P19',
        'Filling-2595'      => 'P19',
        'Packing-1570'      => 'P15',
        'Packing-2055'      => 'P20',
        'Packing-2500'      => 'P21',
        'Packing-2595'      => 'P22',
        'Cont-Smoking'      => 'P35',
        'Mincing-1570-2055' => 'P16',
        'Slicing-1570'      => 'P08',
        'Curing-1570-2500'  => 'P37A',
    ];

    /**
     * Routing is normally "<process>-<location the input is drawn from>", but BC
     * names a few differently. RecipeData.routing is almost entirely null so it
     * cannot be used as the source.
     */
    const PROCESS_ROUTINGS = [
        'Smoking' => 'Cont-Smoking',
    ];

    /**
     * Items the existing stuffing script excludes from order generation.
     */
    const ORDER_GENERATION_EXCLUSIONS = [
        'G2206', 'G2005', 'G1468', 'G2267', 'G2279',
        'G2295', 'G2297', 'G2268', 'J31015806', 'G2210',
    ];

    private function routingFor(?string $process, ?string $location): string
    {
        return self::PROCESS_ROUTINGS[$process] ?? $process . '-' . $location;
    }

    /**
     * Build a production order number the way BC does: a routing-derived prefix,
     * the recipe with its 1210/1220/1230/1240 series compressed to 1/2/3/4, and
     * the id of the record the order came from - here the weighing.
     */
    private function productionOrderNo(string $routing, string $finalRecipe, int $transferId): string
    {
        $prefix = self::ROUTING_PREFIXES[$routing] ?? null;

        if (!$prefix) {
            Log::warning('No production order prefix mapped for routing', ['routing' => $routing]);
            $prefix = 'P00';
        }

        $series = str_replace(['1210', '1220', '1230', '1240'], ['1', '2', '3', '4'], $finalRecipe);

        return $prefix . '_' . $series . '_' . $transferId;
    }

    /**
     * Cheap, cache-backed check for whether this weighing can produce orders at all.
     * Items with no recipe route to the chosen packed item are skipped here so no
     * deferred work is scheduled for them - the recipe graph is already in cache, so
     * this costs nothing on the request itself.
     */
    private function hasRecipeRoute(?string $weighedItem, ?string $packedItem, float $netWeight): bool
    {
        if (!$weighedItem || !$packedItem || $netWeight <= 0) {
            return false;
        }

        if (in_array($weighedItem, self::ORDER_GENERATION_EXCLUSIONS) || in_array($packedItem, self::ORDER_GENERATION_EXCLUSIONS)) {
            return false;
        }

        return (bool) collect($this->cachedPackingRoutes()[$weighedItem] ?? [])
            ->firstWhere('output_item', $packedItem);
    }

    /**
     * Hand the generation off to run once the response has been flushed. Walking the
     * recipe graph and writing to ProductionData on the BC server must not sit
     * between the operator and the next weighing, and nothing on screen waits on the
     * result any more - the Generated Production Orders panel picks it up on reload.
     */
    private function deferProductionOrders(int $transferId, ?string $weighedItem, ?string $packedItem, float $netWeight, ?string $batchNo): void
    {
        if (!$this->hasRecipeRoute($weighedItem, $packedItem, $netWeight)) {
            return;
        }

        // Resolved now, while the request's auth state is still the obvious source.
        $userId = (int) Auth::id();
        $username = Auth::user()->username ?? 'WMS';

        dispatch(function () use ($transferId, $weighedItem, $packedItem, $netWeight, $batchNo, $userId, $username) {
            try {
                $result = $this->generateProductionOrders(
                    $transferId, $weighedItem, $packedItem, $netWeight, $batchNo, $userId, $username
                );

                Log::info('Stuffing production orders: ' . $result['message'], ['transfer_id' => $transferId]);
            } catch (\Exception $e) {
                // The weight is already saved and the operator has moved on, so a
                // failure here is logged rather than surfaced.
                Log::error('Stuffing production order generation failed: ' . $e->getMessage(), [
                    'transfer_id' => $transferId,
                    'weighed_item' => $weighedItem,
                    'packed_item' => $packedItem,
                ]);
            }
        })->afterResponse();
    }

    /**
     * Generate orders for stuffing weighings taken on or after a date that never got
     * any - weighings taken while the feature was switched off, while a recipe was
     * missing, or while the BC write was failing.
     *
     * Weighings that already have orders are left alone: they are filtered out here
     * so the run reports honestly, and generateProductionOrders guards on the same
     * condition anyway, so a repeat run is a no-op rather than a duplicate.
     *
     * Each weighing is stamped with its own timestamp, so a backfill produces the
     * same rows the live run would have produced at the time.
     *
     * @param  callable|null  $onEach  Called with (stdClass $weighing, array $result)
     *                                 after each one, for progress output.
     */
    public function backfillProductionOrders(string $from, ?string $to = null, bool $dryRun = false, ?callable $onEach = null): array
    {
        $fromDate = Carbon::parse($from)->startOfDay();
        $toDate = $to ? Carbon::parse($to)->endOfDay() : now()->endOfDay();

        if ($fromDate->gt($toDate)) {
            throw new \InvalidArgumentException('From date is after the to date.');
        }

        $itemCodes = $this->stuffingItems()->pluck('item_code')->toArray();

        $weighings = DB::table('idt_transfers')
            ->leftJoin('users', 'users.id', '=', 'idt_transfers.user_id')
            ->whereIn('idt_transfers.product_code', $itemCodes)
            ->whereBetween('idt_transfers.created_at', [$fromDate, $toDate])
            ->select(
                'idt_transfers.id',
                'idt_transfers.product_code',
                'idt_transfers.description',
                'idt_transfers.total_weight',
                'idt_transfers.batch_no',
                'idt_transfers.user_id',
                'idt_transfers.created_at',
                'users.username'
            )
            ->orderBy('idt_transfers.created_at')
            ->get();

        // Which of those already have orders, asked as a plain lookup on the indexed
        // idt_transfer_id rather than a correlated NOT EXISTS - against 1.3M
        // idt_transfers rows the optimiser picks a plan for the latter that does not
        // finish. Chunked to stay under SQL Server's 2100 parameter limit.
        $alreadyDone = $weighings->pluck('id')
            ->chunk(1000)
            ->flatMap(fn($ids) => DB::table('generated_production_orders')
                ->whereIn('idt_transfer_id', $ids->all())
                ->distinct()
                ->pluck('idt_transfer_id'))
            ->flip();

        $weighings = $weighings->reject(fn($w) => $alreadyDone->has($w->id))->values();

        $summary = [
            'from' => $fromDate->toDateString(),
            'to' => $toDate->toDateString(),
            'candidates' => $weighings->count(),
            'generated' => 0,
            'orders' => 0,
            'skipped' => 0,
            'failed' => 0,
            'dry_run' => $dryRun,
        ];

        foreach ($weighings as $weighing) {
            // A weighing with no route to its packed item is a skip, not a failure -
            // the live path ignores these too, and reporting them as errors would
            // bury the ones that genuinely broke.
            if (!$this->hasRecipeRoute($weighing->product_code, $weighing->description, (float) $weighing->total_weight)) {
                $summary['skipped']++;
                $result = ['orders' => 0, 'message' => 'No recipe route - skipped.'];

                $onEach && $onEach($weighing, $result);

                continue;
            }

            if ($dryRun) {
                $summary['generated']++;
                $result = ['orders' => 0, 'message' => 'Would generate (dry run).'];

                $onEach && $onEach($weighing, $result);

                continue;
            }

            try {
                $result = $this->generateProductionOrders(
                    (int) $weighing->id,
                    $weighing->product_code,
                    $weighing->description,
                    (float) $weighing->total_weight,
                    $weighing->batch_no,
                    (int) $weighing->user_id,
                    $weighing->username ?? 'WMS',
                    Carbon::parse($weighing->created_at)
                );

                if ($result['orders'] > 0) {
                    $summary['generated']++;
                    $summary['orders'] += $result['orders'];
                } else {
                    $summary['skipped']++;
                }
            } catch (\Exception $e) {
                $summary['failed']++;
                $result = ['orders' => 0, 'message' => 'Failed: ' . $e->getMessage()];

                Log::error('Stuffing production order backfill failed: ' . $e->getMessage(), [
                    'transfer_id' => $weighing->id,
                    'weighed_item' => $weighing->product_code,
                    'packed_item' => $weighing->description,
                ]);
            }

            $onEach && $onEach($weighing, $result);
        }

        return $summary;
    }

    /**
     * Generate one production order per step between the item just weighed and the
     * packed item chosen on the form - two steps normally (stuff, pack), three when
     * the chain passes through smoking.
     *
     * Quantities follow the recipe yields: at each step the carried quantity is
     * divided by that item's input_item_qt_per to get a scale factor, which is then
     * applied to the recipe's batch_size for the output line and to every other
     * input's qt_per for the consumption lines.
     */
    private function generateProductionOrders(int $transferId, ?string $weighedItem, ?string $packedItem, float $netWeight, ?string $batchNo, int $userId, string $username, ?Carbon $at = null): array
    {
        if (CombinedOrders::owns($transferId) || CombinedOrders::covers($weighedItem, $packedItem)) {
            return ['orders' => 0, 'message' => "{$packedItem} is made on combined orders - skipped."];
        }

        if (!$this->hasRecipeRoute($weighedItem, $packedItem, $netWeight)) {
            return ['orders' => 0, 'message' => "No recipe route from {$weighedItem} to {$packedItem} - skipped."];
        }

        if (DB::table('generated_production_orders')->where('idt_transfer_id', $transferId)->exists()) {
            return ['orders' => 0, 'message' => 'Production orders were already generated for this weighing.'];
        }

        $option = collect($this->cachedPackingRoutes()[$weighedItem] ?? [])
            ->firstWhere('output_item', $packedItem);

        $route = $option->route;
        $finalRecipe = end($route)->recipe;
        $planResolver = new PlanResolver();

        $recipeLines = DB::table($this->recipeTable())
            ->whereIn('recipe', collect($route)->pluck('recipe')->unique()->toArray())
            ->select(
                'recipe', 'process', 'output_item', 'output_item_uom', 'output_item_location',
                'batch_size', 'input_item', 'input_item_uom', 'input_item_qt_per', 'input_item_location'
            )
            ->get()
            ->groupBy('recipe');

        $rows = [];
        $carriedItem = $weighedItem;
        $carriedQty = $netWeight;

        // Backfills pass the time of the weighing, so orders generated after the
        // fact carry the date they were produced on rather than the date they were
        // caught up on - the export panel and BC's TransactionDate both read this.
        $now = $at ? $at->copy() : now();

        foreach ($route as $index => $edge) {
            $step = $index + 1;

            $lines = collect($recipeLines[$edge->recipe] ?? [])
                ->where('output_item', $edge->output_item)
                ->unique('input_item')
                ->values();

            $anchor = $lines->firstWhere('input_item', $carriedItem);

            if (!$anchor || (float) $anchor->input_item_qt_per <= 0 || (float) $anchor->batch_size <= 0) {
                Log::warning('Stuffing production order generation stopped', [
                    'transfer_id' => $transferId,
                    'step' => $step,
                    'recipe' => $edge->recipe,
                    'carried_item' => $carriedItem,
                ]);

                return [
                    'orders' => 0,
                    'message' => "Recipe {$edge->recipe} has no usable quantity for {$carriedItem} - no production orders generated.",
                ];
            }

            $scale = $carriedQty / (float) $anchor->input_item_qt_per;
            $outputQty = (float) $anchor->batch_size * $scale;

            $routing = $this->routingFor($edge->process, $anchor->input_item_location);

            $orderNo = $this->productionOrderNo($routing, $finalRecipe, $transferId);

            // BC plan (released order) this execution order fulfils (integration map S8), the batch of it this WMS order
            // is, and its idempotency key (CP23).
            $planNo = $planResolver->openPlanFor($edge->output_item, $anchor->output_item_location, $now->toDateString());
            $batch = $planResolver->batchFor($planNo, $orderNo);

            $common = [
                'production_order_no' => $orderNo,
                'plan_order_no' => $planNo,
                'plan_matched_by' => $planNo ? 'generation' : null,
                'plan_matched_at' => $planNo ? $now : null,
                'plan_line_no' => $batch->plan_line_no ?? null,
                'plan_batch_no' => $batch->batch_no ?? null,
                'batch_code' => $batch->batch_code ?? null,
                'batch_completed' => 1,
                'transaction_id' => PlanResolver::transactionId('GPO', $orderNo),
                'routing' => $routing,
                'process' => $edge->process,
                'recipe' => $edge->recipe,
                'step' => $step,
                'idt_transfer_id' => $transferId,
                'weighed_item' => $weighedItem,
                'packed_item' => $packedItem,
                'batch_no' => $batchNo,
                'net_weight' => $netWeight,
            ] + (\App\Services\Stuffing\BatchSender::installed() && $batchNo && $packedItem
                ? ['batch_uid' => \App\Services\Stuffing\BatchSender::batchId((string) $batchNo, (string) $packedItem, $now->toDateString())] : []) + [
                'user_id' => $userId,
                'transaction_date' => $now->toDateString(),
                'created_at' => $now,
                'updated_at' => $now,
            ];

            // Line 1000 is the produced item and carries its own recipe; the
            // consumption lines that follow carry the packing recipe the whole
            // chain is being produced for, as BC's orders do.
            $rows[] = $common + [
                'line_no' => 1000,
                'item_no' => $edge->output_item,
                'quantity' => round($outputQty, 5),
                'uom' => $anchor->output_item_uom,
                'location_code' => $anchor->output_item_location,
                'external_document_no' => $edge->recipe,
                'line_type' => 'output',
            ];

            $lineNo = 2000;

            foreach ($lines as $line) {
                $rows[] = $common + [
                    'line_no' => $lineNo,
                    'item_no' => $line->input_item,
                    'quantity' => round((float) $line->input_item_qt_per * $scale, 5),
                    'uom' => $line->input_item_uom,
                    'location_code' => $line->input_item_location,
                    'external_document_no' => $finalRecipe,
                    'line_type' => 'consumption',
                ];

                $lineNo += 1000;
            }

            $carriedItem = $edge->output_item;
            $carriedQty = $outputQty;
        }

        DB::table('generated_production_orders')->insert($rows);

        // In review mode the orders wait for the batch's dispatch weight: they are written to
        // ProductionData when the batch is harmonized (Harmonize stuffing batches, or stuffing:harmonize).
        $writer = app(ProductionDataWriter::class);
        $pushed = \App\Services\Stuffing\BatchSender::holds()
            ? ($writer->enabled() ? ', held for Send stuffing to BC' : '')
            : ($writer->holdsForHarmonization()
                ? ($writer->enabled() ? ', held for harmonization' : '')
                : $writer->write($rows, $username));

        $orders = count($route);

        return [
            'orders' => $orders,
            'message' => $orders . ' production order(s) generated, ' . count($rows) . ' lines' . $pushed . '.',
        ];
    }

    public function saveStuffingWeights(Request $request, Helpers $helpers) {
        if (!$request->filled('chopping_run')) {
            $batch = (string) $request->input('batch_no', '');
            $existing = DB::table('upstream_orders')->where('process', 'Stuffing')->where('batch_no', $batch)->first();
            if (!$existing) {
                $existing = DB::table('combined_orders')->where('batch_no', $batch)->where('mass_item', $request->input('product_code'))
                    ->whereBetween('plan_date', [today()->subDays(30)->toDateString(), today()->addDays(30)->toDateString()])->first();
            }
            if ($existing) {
                abort_if((float) $existing->input_kg > 0, 409, 'This stuffing order has already been received. Open its forward order from the linked list.');
                abort(422, 'Select the completed chopping order before receiving this planned stuffing batch.');
            }
        }
        if ($request->filled('chopping_run')) {
            $data = $request->validate(['chopping_run' => 'required|integer', 'targets' => 'required|array|min:1|max:10', 'targets.*' => 'required|string|distinct|max:60',
                'reading' => 'required|numeric|gt:0', 'shift' => 'nullable|in:'.implode(',', array_keys(config('combined.shifts')))]);
            $tare = (float) (DB::table('scale_configs')->where('section', 'stuffing')->value('tareweight') ?? 40);
            $result = (new \App\Services\Combined\ChoppingHandoff())->receive($data['chopping_run'], $data['targets'], round($data['reading'] - $tare, 5),
                Auth::id(), $data['shift'] ?? null, $request->input('manual_weight') === 'on');
            return response()->json(['success' => true, 'message' => 'Chopped mass received into the selected stuffing batch IDs.',
                'redirect' => route('stuffing_weights', ['workdate' => $result['workdate'], 'linked_run' => $result['run_id']]),
                'packing_url' => route('sausage_idt', ['plan' => $result['plan_no']])]);
        }
        $request->validate(['shift' => 'nullable|in:'.implode(',', array_keys(config('combined.shifts')))]);
        $manual_weight = 0;
        if ($request->manual_weight == 'on') {
            $manual_weight = 1;
        }

        try {
            $data = [
                'product_code' => $request->product_code,
                'location_code' => '',
                'total_weight' => $request->net_weight,
                'transfer_from' => '',
                'batch_no' => $request->batch_no,
                'output_item' => $request->output_item,
                'manual_weight' => $manual_weight,
                'shift' => $request->input('shift'),
                'user_id' => Auth::id(),
                'receiver_total_weight' => $request->net_weight,
                'received_by' => Auth::id(),
                'transfer_type' => 0,
            ];
            $transferId = DB::table('idt_transfers')->insertGetId($data);

            //write to rabbitmq
            $data['timestamp'] = now()->toDateTimeString();
            //$helpers->publishToQueue($data, 'stuffing_transfers.bc');

            // Queued to run once this response is on its way out, and skipped
            // altogether when the item has no recipe route - the operator gets the
            // scale back straight away either way.
            $this->deferProductionOrders(
                $transferId,
                $request->product_code,
                $request->output_item,
                (float) $request->net_weight,
                $request->batch_no
            );

            $response = response()->json([
                'success' => true,
                'message' => 'Stuffing weight saved successfully',
            ]);

            // IIS runs PHP over FastCGI, where fastcgi_finish_request() does not
            // exist, so the flush in Response::send() is all that ends the body. A
            // declared length is what lets the browser treat it as complete instead
            // of holding the connection open while the orders are generated.
            $response->headers->set('Content-Length', strlen($response->getContent()));

            return $response;

        } catch (\Exception $e) {
            Log::error($e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to save stuffing weight. Error: ' . $e->getMessage()]);
        }
    }
}
