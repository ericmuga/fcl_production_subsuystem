<?php

namespace App\Http\Controllers;

use App\Services\BcPlans\PlanReports;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** MRP reports: material requirements and execution rate per item and location, for plans due in a date range. */
class PlanReportsController extends Controller
{
    public const REQUIREMENT_COLUMNS = [
        'date' => 'Due date', 'item_no' => 'Item', 'description' => 'Description', 'location_code' => 'Location', 'uom' => 'Unit',
        'firm_planned_need' => 'Firm planned need', 'released_need' => 'Released need', 'consumed' => 'Consumed in WMS',
        'remaining' => 'Remaining need', 'stock' => 'Stock (BC)', 'on_po' => 'On purchase order (BC)', 'shortage' => 'Shortage',
        'ws_supply' => 'Worksheet supply (BC)', 'ws_need' => 'Worksheet component need (BC)', 'ws_lines' => 'Worksheet lines',
    ];

    public const EXECUTION_COLUMNS = [
        'date' => 'Due date', 'item_no' => 'Item', 'description' => 'Description', 'location_code' => 'Location', 'uom' => 'Unit',
        'firm_planned' => 'Firm planned (not released)', 'planned' => 'Planned', 'posted_wms' => 'Posted in WMS',
        'posted_bc' => 'Posted in BC', 'remaining' => 'Remaining', 'rate_wms' => 'Execution % (WMS)', 'rate_bc' => 'Execution % (BC)',
        'orders' => 'Orders', 'closed' => 'Closed orders',
    ];

    public const YIELD_COLUMNS = [
        'date' => 'Date', 'section' => 'Section', 'item_no' => 'Item', 'description' => 'Description', 'location_code' => 'Location',
        'batches' => 'Batches', 'measured_in_kg' => 'Input kg', 'output_kg' => 'Output kg', 'loss_kg' => 'Loss kg',
        'yield' => 'Yield %', 'recipe_yield' => 'Recipe yield %', 'variance' => 'Variance (points)',
        'low_yield' => 'Lowest batch %', 'high_yield' => 'Highest batch %', 'waiting' => 'Batches without output', 'waiting_kg' => 'Their input kg',
    ];

    public function index(Request $request)
    {
        $data = $request->validate([
            'view' => 'nullable|in:requirements,execution,yield', 'from' => 'nullable|date', 'to' => 'nullable|date|after_or_equal:from',
            'location' => 'nullable|string|max:10', 'item' => 'nullable|string|max:20', 'section' => 'nullable|string|max:30',
            'by_day' => 'nullable|boolean', 'shortages' => 'nullable|boolean', 'export' => 'nullable|in:csv',
        ]);
        $view = $data['view'] ?? 'requirements';
        $past = in_array($view, ['execution', 'yield'], true);
        $from = $data['from'] ?? ($past ? today()->startOfWeek()->toDateString() : today()->toDateString());
        $to = $data['to'] ?? ($past ? today()->toDateString() : today()->addDays(6)->toDateString());
        $location = ($data['location'] ?? '') ?: null;
        $item = ($data['item'] ?? '') ?: null;
        $section = (($data['section'] ?? 'all') !== 'all') ? $data['section'] : null;
        $byDay = (bool) ($data['by_day'] ?? false);
        $shortagesOnly = (bool) ($data['shortages'] ?? false);

        $reports = new PlanReports();
        $bySection = [];
        if ($view === 'yield') {
            $section = isset(PlanReports::YIELD_SECTIONS[$section]) ? $section : null;
            $rows = $reports->yields($from, $to, $location, $item, $section, $byDay);
            $bySection = PlanReports::yieldBySection($rows);
            $columns = self::YIELD_COLUMNS;
        } elseif ($view === 'execution') {
            $rows = $reports->execution($from, $to, $location, $item, $section, $byDay);
            $columns = self::EXECUTION_COLUMNS;
        } else {
            $rows = $reports->requirements($from, $to, $location, $item, $section, $byDay);
            if ($shortagesOnly) {
                $rows = array_values(array_filter($rows, fn($r) => $r['shortage'] > 0));
            }
            $columns = self::REQUIREMENT_COLUMNS;
        }
        if (!$byDay) {
            unset($columns['date']);
        }

        if (($data['export'] ?? null) === 'csv') {
            $name = ['execution' => 'execution-rate', 'yield' => 'yield', 'requirements' => 'material-requirements'][$view] . "_{$from}_{$to}.csv";
            return response(PlanReports::csv($rows, $columns), 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="' . $name . '"',
            ]);
        }

        $totals = [];
        foreach (array_keys($columns) as $k) {
            if (!in_array($k, ['date', 'item_no', 'description', 'location_code', 'uom', 'rate_wms', 'rate_bc'], true)) {
                $totals[$k] = array_sum(array_map(fn($r) => (float) ($r[$k] ?? 0), $rows));
            }
        }
        if ($view === 'execution') {
            $totals['rate_wms'] = ($totals['planned'] ?? 0) > 0 ? round($totals['posted_wms'] / $totals['planned'] * 100, 1) : null;
            $totals['rate_bc'] = ($totals['planned'] ?? 0) > 0 ? round($totals['posted_bc'] / $totals['planned'] * 100, 1) : null;
        }

        $title = ['execution' => 'Execution Rate', 'yield' => 'Yield per Section', 'requirements' => 'Material Requirements'][$view];
        $sections = $view === 'yield' ? PlanReports::YIELD_SECTIONS
            : array_combine($s = array_values(array_unique(array_values(config('bc_plan.sections', [])))), $s);
        $locations = $view === 'yield' ? array_values(array_unique(array_filter(array_column($rows, 'location_code')))) + ($location ? [$location] : [])
            : DB::table('bc_plan_orders')->distinct()->orderBy('location_code')->pluck('location_code')->all();
        sort($locations);
        $bcError = $reports->bcError;
        $choppedElsewhere = $reports->choppedElsewhere;
        return view('planned_orders.reports', compact('title', 'view', 'from', 'to', 'location', 'item', 'section', 'byDay',
            'shortagesOnly', 'rows', 'columns', 'totals', 'sections', 'locations', 'bcError', 'bySection', 'choppedElsewhere'));
    }
}
