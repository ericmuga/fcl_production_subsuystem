<?php

namespace App\Services\BcRecipes;

use App\Services\BcPlans\BcExtension;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Copies the recipes BC uses into bc_recipes and bc_recipe_lines. Only reads BC.
 *
 * Which BOM: the stockkeeping unit's, where it has one; otherwise the item card's.
 * Which version, as BC picks it: the certified version with the latest starting date up to today, otherwise the BOM
 * itself. Lines: those valid today (starting and ending dates).
 *
 * Everything is read from BC first, then the copy is replaced in one transaction: a failed read changes nothing.
 */
class BcRecipeCopy
{
    private const BLANK_DATE = '1753-01-01';
    private const STATUS = [0 => 'New', 1 => 'Certified', 2 => 'Under Development', 3 => 'Closed'];
    private const REPLENISHMENT = [0 => 'Purchase', 1 => 'Prod. Order', 2 => 'Transfer', 3 => 'Assembly'];
    private const LINE_TYPE = [0 => '', 1 => 'Item', 2 => 'Production BOM'];

    private $conn;
    private $company;
    private $baseApp;
    private $extApp;

    public function __construct(?array $config = null)
    {
        $config = $config ?? config('bc_plan.sql');
        $this->conn = $config['connection'];
        $this->company = $config['company'];
        $this->baseApp = $config['base_app_id'];
        $this->extApp = $config['ext_app_id'];
    }

    /** @return array{recipes:int, boms:int, lines:int, seconds:float, source:string} */
    public function refresh(?string $by = null, ?string $today = null): array
    {
        $lock = Cache::lock('bc_recipes_refresh', 600);
        if (!$lock->get()) {
            throw new RuntimeException('A refresh is already running. Try again in a few minutes.');
        }
        try {
            $started = microtime(true);
            $today = $today ?? now()->toDateString();
            [$recipes, $lines, $source] = $this->read($today);
            if (!$recipes) {
                throw new RuntimeException("BC ({$source}) returned no items with a production BOM. The copy was not changed.");
            }

            $result = ['recipes' => count($recipes), 'boms' => count(array_unique(array_column($recipes, 'bom_no'))),
                'lines' => count($lines), 'source' => $source];
            DB::transaction(function () use ($recipes, $lines, $by, $started, &$result) {
                DB::table('bc_recipe_lines')->delete();
                DB::table('bc_recipes')->delete();
                foreach (array_chunk($recipes, 100) as $chunk) {
                    DB::table('bc_recipes')->insert($chunk);
                }
                foreach (array_chunk($lines, 100) as $chunk) {
                    DB::table('bc_recipe_lines')->insert($chunk);
                }
                $result['seconds'] = round(microtime(true) - $started, 1);
                DB::table('bc_recipe_refreshes')->insert(['refreshed_at' => now(), 'refreshed_by' => $by, 'source' => $result['source'],
                    'recipes' => $result['recipes'], 'boms' => $result['boms'], 'lines' => $result['lines'], 'seconds' => $result['seconds']]);
            });

            return $result;
        } finally {
            $lock->release();
        }
    }

    private function db()
    {
        return DB::connection($this->conn);
    }

    private function t(string $table): string
    {
        return '[' . str_replace(']', ']]', "{$this->company}\${$table}\${$this->baseApp}") . ']';
    }

    private function columns(string $rawTable): array
    {
        return array_map(fn($r) => $r->name, $this->db()->select(
            'SELECT name FROM sys.columns WHERE object_id = OBJECT_ID(?)', ['dbo.[' . str_replace(']', ']]', $rawTable) . ']']));
    }

    private static function date($value): ?string
    {
        $date = $value === null ? null : substr((string) $value, 0, 10);
        return $date === null || $date <= self::BLANK_DATE ? null : $date;
    }

    private static function text($value): string
    {
        return trim((string) $value);
    }

    /** @return array{0: array, 1: array, 2: string} recipe rows, line rows, where they came from */
    private function read(string $today): array
    {
        $where = $this->db()->selectOne('SELECT @@SERVERNAME AS s, DB_NAME() AS d');
        $source = "{$where->s} / {$where->d} / {$this->company}";

        $items = $this->db()->select("SELECT [No_] AS no, [Description] AS descr, [Base Unit of Measure] AS unit, [Blocked] AS blocked,
                [Replenishment System] AS repl, [Production BOM No_] AS bom, [Routing No_] AS routing
            FROM {$this->t('Item')}");
        $skus = $this->db()->select("SELECT [Item No_] AS item, [Location Code] AS loc, [Variant Code] AS variant,
                [Replenishment System] AS repl, [Production BOM No_] AS bom, [Routing No_] AS routing
            FROM {$this->t('Stockkeeping Unit')} WHERE [Production BOM No_] <> ''");
        $headers = collect($this->db()->select("SELECT [No_] AS no, [Description] AS descr, [Unit of Measure Code] AS unit, [Status] AS status
            FROM {$this->t('Production BOM Header')}"))->keyBy(fn($h) => strtoupper(self::text($h->no)));
        $versions = collect($this->db()->select("SELECT [Production BOM No_] AS bom, [Version Code] AS ver, [Description] AS descr,
                [Unit of Measure Code] AS unit, [Status] AS status, [Starting Date] AS start
            FROM {$this->t('Production BOM Version')}"))->groupBy(fn($v) => strtoupper(self::text($v->bom)));

        $ext = BcExtension::of($this->company, 'Production BOM Line', $this->baseApp, $this->extApp,
            ['Production BOM No_', 'Version Code', 'Line No_'], fn($table) => $this->columns($table));
        $location = $ext->has('Location Code')
            ? ['e.[Location Code]', "LEFT JOIN {$ext->sql} e ON e.[Production BOM No_] = l.[Production BOM No_]
                AND e.[Version Code] = l.[Version Code] AND e.[Line No_] = l.[Line No_]"]
            : ["''", ''];
        $bcLines = collect($this->db()->select("SELECT l.[Production BOM No_] AS bom, l.[Version Code] AS ver, l.[Line No_] AS line,
                l.[Type] AS type, l.[No_] AS no, l.[Description] AS descr, l.[Variant Code] AS variant, l.[Unit of Measure Code] AS unit,
                l.[Quantity per] AS qty, l.[Scrap _] AS scrap, {$location[0]} AS loc, l.[Routing Link Code] AS link, l.[Position] AS position,
                l.[Starting Date] AS start, l.[Ending Date] AS ending
            FROM {$this->t('Production BOM Line')} l {$location[1]}
            ORDER BY l.[Production BOM No_], l.[Version Code], l.[Line No_]"))
            ->groupBy(fn($l) => strtoupper(self::text($l->bom)) . '|' . strtoupper(self::text($l->ver)));

        // The version BC uses today, per BOM
        $inUse = [];
        $version = function (string $bom) use ($versions, $today, &$inUse) {
            if (!array_key_exists($bom, $inUse)) {
                $inUse[$bom] = collect($versions->get($bom, []))
                    ->filter(fn($v) => (int) $v->status === 1 && (self::date($v->start) ?? '') <= $today)
                    ->sortBy(fn($v) => (self::date($v->start) ?? '') . '|' . self::text($v->ver))
                    ->last();
            }
            return $inUse[$bom];
        };

        $recipes = [];
        $used = [];
        $add = function ($item, string $loc, string $variant, string $source, $repl, $routing, $bomNo) use (&$recipes, &$used, $headers, $version, $bcLines, $today) {
            $bom = strtoupper(self::text($bomNo));
            $header = $headers->get($bom);
            $ver = $version($bom);
            $verCode = $ver ? self::text($ver->ver) : '';
            $key = $bom . '|' . strtoupper($verCode);
            $used[$key] = [$bom, $verCode];
            $count = collect($bcLines->get($key, []))->filter(fn($l) => self::validOn($l, $today))->count();
            $recipes[] = [
                'item_no' => self::text($item->no), 'item_description' => self::text($item->descr),
                'location_code' => $loc, 'variant_code' => $variant, 'source' => $source,
                'replenishment' => self::REPLENISHMENT[(int) $repl] ?? (string) $repl, 'routing_no' => self::text($routing),
                'base_unit' => self::text($item->unit), 'item_blocked' => (int) $item->blocked ? 1 : 0,
                'bom_no' => $bom, 'bom_description' => $header ? self::text($header->descr) : '(BOM not found in BC)',
                'bom_status' => $header ? (self::STATUS[(int) $header->status] ?? (string) $header->status) : null,
                'version_code' => $verCode, 'version_description' => $ver ? self::text($ver->descr) : null,
                'version_status' => $ver ? 'Certified' : null, 'starting_date' => $ver ? self::date($ver->start) : null,
                'unit_of_measure' => $ver ? self::text($ver->unit) : ($header ? self::text($header->unit) : null),
                'line_count' => $count,
            ];
        };

        $byNo = [];
        foreach ($items as $item) {
            $byNo[strtoupper(self::text($item->no))] = $item;
            if (self::text($item->bom) !== '') {
                $add($item, '', '', 'Item', $item->repl, $item->routing, $item->bom);
            }
        }
        foreach ($skus as $sku) {
            $item = $byNo[strtoupper(self::text($sku->item))] ?? (object) ['no' => $sku->item, 'descr' => '(item not found in BC)', 'unit' => null, 'blocked' => 0];
            $add($item, self::text($sku->loc), self::text($sku->variant), 'SKU', $sku->repl, $sku->routing, $sku->bom);
        }

        $lines = [];
        foreach ($used as $key => [$bom, $verCode]) {
            foreach ($bcLines->get($key, []) as $l) {
                if (!self::validOn($l, $today)) {
                    continue;
                }
                $lines[] = [
                    'bom_no' => $bom, 'version_code' => $verCode, 'line_no' => (int) $l->line,
                    'type' => self::LINE_TYPE[(int) $l->type] ?? (string) $l->type, 'component_no' => self::text($l->no),
                    'description' => self::text($l->descr), 'variant_code' => self::text($l->variant), 'unit_of_measure' => self::text($l->unit),
                    'quantity_per' => (string) $l->qty, 'scrap_percent' => (string) $l->scrap, 'location_code' => self::text($l->loc),
                    'routing_link_code' => self::text($l->link), 'position' => self::text($l->position),
                    'starting_date' => self::date($l->start), 'ending_date' => self::date($l->ending),
                ];
            }
        }

        return [$recipes, $lines, $source];
    }

    private static function validOn($line, string $today): bool
    {
        $start = self::date($line->start);
        $end = self::date($line->ending);
        return ($start === null || $start <= $today) && ($end === null || $end >= $today);
    }
}
