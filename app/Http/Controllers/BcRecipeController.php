<?php

namespace App\Http\Controllers;

use App\Exports\BcRecipesExport;
use App\Services\BcRecipes\BcRecipeCopy;
use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;

/** Read-only copy of the recipes BC uses. Everyone signed in can look; admins refresh and download. */
class BcRecipeController extends Controller
{
    public const FILTERS = ['item', 'component', 'location', 'version', 'status', 'replenishment', 'view'];

    public function __construct()
    {
        $this->middleware('auth');
    }

    public static function isAdmin(): bool
    {
        return in_array((string) optional(Auth::user())->role, config('recipes.bc_admin_roles', ['admin']), true);
    }

    public function index(Request $request)
    {
        $filters = self::filters($request);
        $rows = $filters['view'] === 'lines'
            ? self::lines($filters)->paginate(100)
            : self::recipes($filters)->orderBy('r.item_no')->orderBy('r.location_code')->orderBy('r.variant_code')->paginate(100);
        $rows->appends(array_filter($filters));

        return view('recipes.bc.index', [
            'title' => 'Recipes in BC',
            'rows' => $rows,
            'filters' => $filters,
            'refresh' => DB::table('bc_recipe_refreshes')->orderByDesc('id')->first(),
            'locations' => DB::table('bc_recipes')->where('location_code', '<>', '')->distinct()->orderBy('location_code')->pluck('location_code'),
            'replenishments' => DB::table('bc_recipes')->whereNotNull('replenishment')->distinct()->orderBy('replenishment')->pluck('replenishment'),
            'admin' => self::isAdmin(),
        ]);
    }

    public function refresh(Request $request)
    {
        abort_unless(self::isAdmin(), 403);
        try {
            $r = (new BcRecipeCopy())->refresh(optional(Auth::user())->username);
            Toastr::success("Copied {$r['recipes']} recipes ({$r['boms']} BOMs, {$r['lines']} lines) from {$r['source']} in {$r['seconds']} s.", 'Recipes in BC');
        } catch (\Throwable $e) {
            Log::error('BC recipe refresh failed', ['error' => $e->getMessage()]);
            Toastr::error('Refresh failed, so the copy was not changed: ' . mb_substr($e->getMessage(), 0, 200), 'Recipes in BC');
        }
        return redirect()->route('bc_recipes', array_filter(self::filters($request)));
    }

    public function export(Request $request)
    {
        abort_unless(self::isAdmin(), 403);
        $filters = self::filters($request);
        $refresh = DB::table('bc_recipe_refreshes')->orderByDesc('id')->first();
        $stamp = $refresh ? date('Y-m-d Hi', strtotime($refresh->refreshed_at)) : 'never refreshed';

        return Excel::download(new BcRecipesExport($filters, $refresh), "Recipes in BC ({$stamp}).xlsx");
    }

    public static function filters(Request $request): array
    {
        $f = [];
        foreach (self::FILTERS as $name) {
            $f[$name] = trim((string) $request->query($name, $request->input($name, '')));
        }
        $f['view'] = $f['view'] === 'lines' ? 'lines' : 'recipes';
        return $f;
    }

    /** Recipes (one row per item, location and variant), filtered. */
    public static function recipes(array $f)
    {
        $like = fn(string $v) => '%' . str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $v) . '%';
        return DB::table('bc_recipes AS r')
            ->select('r.*')
            ->when($f['item'] !== '', fn($q) => $q->where(fn($w) => $w->where('r.item_no', 'like', $like($f['item']))
                ->orWhere('r.item_description', 'like', $like($f['item']))->orWhere('r.bom_no', 'like', $like($f['item']))))
            ->when($f['location'] === '-', fn($q) => $q->where('r.location_code', ''))
            ->when(!in_array($f['location'], ['', '-'], true), fn($q) => $q->where('r.location_code', $f['location']))
            ->when($f['version'] === 'base', fn($q) => $q->where('r.version_code', ''))
            ->when($f['version'] === 'any', fn($q) => $q->where('r.version_code', '<>', ''))
            ->when(!in_array($f['version'], ['', 'base', 'any'], true), fn($q) => $q->where('r.version_code', $f['version']))
            ->when($f['status'] === 'certified', fn($q) => $q->where(fn($w) => $w->where('r.version_code', '<>', '')->orWhere('r.bom_status', 'Certified')))
            ->when($f['status'] === 'not', fn($q) => $q->where('r.version_code', '')->where(fn($w) => $w->whereNull('r.bom_status')->orWhere('r.bom_status', '<>', 'Certified')))
            ->when($f['replenishment'] !== '', fn($q) => $q->where('r.replenishment', $f['replenishment']))
            ->when($f['component'] !== '', fn($q) => $q->whereExists(fn($e) => $e->from('bc_recipe_lines AS c')
                ->whereColumn('c.bom_no', 'r.bom_no')->whereColumn('c.version_code', 'r.version_code')
                ->where(fn($w) => $w->where('c.component_no', 'like', $like($f['component']))->orWhere('c.description', 'like', $like($f['component'])))));
    }

    /** Lines of the filtered recipes; the component filter also limits the lines. */
    public static function lines(array $f)
    {
        $like = fn(string $v) => '%' . str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $v) . '%';
        return self::recipes($f)
            ->join('bc_recipe_lines AS l', fn($j) => $j->on('l.bom_no', '=', 'r.bom_no')->on('l.version_code', '=', 'r.version_code'))
            ->select('r.item_no', 'r.item_description', 'r.location_code AS item_location', 'r.variant_code AS item_variant', 'r.bom_no',
                'r.version_code', 'r.unit_of_measure AS bom_unit', 'l.line_no', 'l.type', 'l.component_no', 'l.description', 'l.variant_code',
                'l.unit_of_measure', 'l.quantity_per', 'l.scrap_percent', 'l.location_code', 'l.routing_link_code', 'l.position',
                'l.starting_date', 'l.ending_date')
            ->when($f['component'] !== '', fn($q) => $q->where(fn($w) => $w->where('l.component_no', 'like', $like($f['component']))
                ->orWhere('l.description', 'like', $like($f['component']))))
            ->orderBy('r.item_no')->orderBy('r.location_code')->orderBy('r.variant_code')->orderBy('l.line_no');
    }
}
