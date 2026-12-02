<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BcRecipes\BcRecipeCopy;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Recipes in BC: the copy picks the BOM and version BC uses, only admins refresh or download, a failed read changes nothing. */
class BcRecipesTest extends TestCase
{
    use DatabaseTransactions;

    private const BASE = '11111111-1111-1111-1111-111111111111';
    private const EXT = '22222222-2222-2222-2222-222222222222';

    private function config(): array
    {
        return ['connection' => config('database.default'), 'company' => 'ZZREC', 'base_app_id' => self::BASE, 'ext_app_id' => self::EXT, 'locations' => []];
    }

    private function t(string $table, string $suffix = ''): string
    {
        return '[ZZREC$' . $table . '$' . self::BASE . $suffix . ']';
    }

    /** A small BC: items, a SKU with its own BOM, versions and lines with dates. */
    private function bc(): void
    {
        DB::unprepared("CREATE TABLE {$this->t('Item')} ([No_] nvarchar(20), [Description] nvarchar(100), [Base Unit of Measure] nvarchar(10),
            [Blocked] tinyint, [Replenishment System] int, [Production BOM No_] nvarchar(20), [Routing No_] nvarchar(20))");
        DB::unprepared("INSERT {$this->t('Item')} VALUES ('ZJ1', 'Sausage 1', 'KG', 0, 1, 'ZB1', 'R1'), ('ZJ2', 'Sausage 2', 'KG', 1, 1, 'ZB2', ''),
            ('ZH1', 'Casing', 'M', 0, 0, '', '')");
        DB::unprepared("CREATE TABLE {$this->t('Stockkeeping Unit')} ([Item No_] nvarchar(20), [Location Code] nvarchar(10), [Variant Code] nvarchar(10),
            [Replenishment System] int, [Production BOM No_] nvarchar(20), [Routing No_] nvarchar(20))");
        DB::unprepared("INSERT {$this->t('Stockkeeping Unit')} VALUES ('ZJ1', '3600', '', 1, 'ZB1-3600', ''), ('ZJ1', '3535', '', 1, '', '')");
        DB::unprepared("CREATE TABLE {$this->t('Production BOM Header')} ([No_] nvarchar(20), [Description] nvarchar(100), [Unit of Measure Code] nvarchar(10), [Status] int)");
        DB::unprepared("INSERT {$this->t('Production BOM Header')} VALUES ('ZB1', 'BOM 1', 'BATCH', 1), ('ZB1-3600', 'BOM 1 export', 'BATCH', 1), ('ZB2', 'BOM 2', 'KG', 2)");
        DB::unprepared("CREATE TABLE {$this->t('Production BOM Version')} ([Production BOM No_] nvarchar(20), [Version Code] nvarchar(20), [Description] nvarchar(100),
            [Unit of Measure Code] nvarchar(10), [Status] int, [Starting Date] datetime)");
        // ZB1: COMBINED has started, V9 starts later, OLD is older, NEW is not certified
        DB::unprepared("INSERT {$this->t('Production BOM Version')} VALUES ('ZB1', 'OLD', 'old', 'BATCH', 1, '2026-01-01'), ('ZB1', 'COMBINED', 'combined', 'BATCH', 1, '2026-11-30'),
            ('ZB1', 'V9', 'later', 'BATCH', 1, '2027-01-01'), ('ZB1', 'NEW', 'draft', 'BATCH', 0, '2026-12-01')");
        DB::unprepared("CREATE TABLE {$this->t('Production BOM Line')} ([Production BOM No_] nvarchar(20), [Version Code] nvarchar(20), [Line No_] int, [Type] int,
            [No_] nvarchar(20), [Description] nvarchar(100), [Variant Code] nvarchar(10), [Unit of Measure Code] nvarchar(10), [Quantity per] decimal(38,20),
            [Scrap _] decimal(38,20), [Routing Link Code] nvarchar(10), [Position] nvarchar(10), [Starting Date] datetime, [Ending Date] datetime)");
        DB::unprepared("INSERT {$this->t('Production BOM Line')} VALUES
            ('ZB1', '', 10000, 1, 'ZG1', 'Mass', '', 'KG', 80, 0, '', '', '1753-01-01', '1753-01-01'),
            ('ZB1', 'COMBINED', 10000, 1, 'ZG2', 'Mass 2', '', 'KG', 81.5, 0, '', '', '1753-01-01', '1753-01-01'),
            ('ZB1', 'COMBINED', 20000, 1, 'ZH1', 'Casing', '', 'M', 12.25, 0, '', '', '1753-01-01', '1753-01-01'),
            ('ZB1', 'COMBINED', 30000, 1, 'ZH9', 'Ended', '', 'PCS', 1, 0, '', '', '1753-01-01', '2026-11-01'),
            ('ZB1-3600', '', 10000, 1, 'ZG2', 'Mass 2', '', 'KG', 80, 0, '', '', '1753-01-01', '1753-01-01'),
            ('ZB2', '', 10000, 1, 'ZG3', 'Mass 3', '', 'KG', 1, 0, '', '', '1753-01-01', '1753-01-01')");
        DB::unprepared("CREATE TABLE {$this->t('Production BOM Line', '$ext')} ([Production BOM No_] nvarchar(20), [Version Code] nvarchar(20), [Line No_] int,
            [Location Code$" . self::EXT . '] nvarchar(10))');
        DB::unprepared("INSERT {$this->t('Production BOM Line', '$ext')} VALUES ('ZB1', 'COMBINED', 20000, '2055')");
    }

    private function user(string $role): User
    {
        $user = User::firstOrCreate(['username' => 'zz_test_bcrec_' . $role], ['email' => "zz_test_bcrec_{$role}@example.invalid"]);
        $user->forceFill(['role' => $role])->save();  // role is not mass assignable
        return $user;
    }

    public function test_the_copy_holds_the_bom_and_version_bc_uses()
    {
        $this->bc();
        $r = (new BcRecipeCopy($this->config()))->refresh('tester', '2026-12-02');
        $this->assertSame(['recipes' => 3, 'boms' => 3, 'lines' => 4], array_intersect_key($r, array_flip(['recipes', 'boms', 'lines'])));

        $recipes = DB::table('bc_recipes')->orderBy('item_no')->orderBy('location_code')->get()->keyBy(fn($x) => $x->item_no . '|' . $x->location_code);
        $this->assertSame(['ZJ1|', 'ZJ1|3600', 'ZJ2|'], $recipes->keys()->all(), 'a SKU without its own BOM uses the item card');
        $this->assertSame(['COMBINED', '2026-11-30', 2], [$recipes['ZJ1|']->version_code, substr($recipes['ZJ1|']->starting_date, 0, 10), (int) $recipes['ZJ1|']->line_count]);
        $this->assertSame(['ZB1-3600', ''], [$recipes['ZJ1|3600']->bom_no, $recipes['ZJ1|3600']->version_code]);
        $this->assertSame(['Under Development', '1'], [$recipes['ZJ2|']->bom_status, (string) $recipes['ZJ2|']->item_blocked]);

        $lines = DB::table('bc_recipe_lines')->where('bom_no', 'ZB1')->orderBy('line_no')->get();
        $this->assertSame(['ZG2', 'ZH1'], $lines->pluck('component_no')->all(), 'only the COMBINED lines still valid');
        $this->assertSame(['2055', 12.25], [$lines[1]->location_code, (float) $lines[1]->quantity_per]);
    }

    public function test_a_failed_read_leaves_the_copy_as_it_was()
    {
        $this->bc();
        (new BcRecipeCopy($this->config()))->refresh('tester', '2026-12-02');
        DB::unprepared("DROP TABLE {$this->t('Production BOM Line')}");
        try {
            (new BcRecipeCopy($this->config()))->refresh('tester', '2026-12-02');
            $this->fail('the refresh should fail');
        } catch (\Throwable $e) {
            $this->assertSame(3, DB::table('bc_recipes')->count());
            $this->assertSame(4, DB::table('bc_recipe_lines')->count());
        }
    }

    public function test_everyone_can_view_and_only_admins_refresh_or_download()
    {
        $this->bc();
        (new BcRecipeCopy($this->config()))->refresh('tester', '2026-12-02');
        config(['bc_plan.sql' => $this->config()]);

        $user = $this->user('user');
        $this->actingAs($user)->get('/bc-recipes?item=ZJ1')->assertOk()->assertSee('COMBINED')->assertDontSee('bc-recipes/export');
        $this->actingAs($user)->get('/bc-recipes?view=lines&item=ZJ1&component=casing')->assertOk()->assertSee('ZH1')->assertDontSee('ZG2');
        $this->actingAs($user)->get('/bc-recipes/export')->assertForbidden();
        $this->actingAs($user)->post('/bc-recipes/refresh')->assertForbidden();

        $admin = $this->user('admin');
        $this->actingAs($admin)->get('/bc-recipes')->assertOk()->assertSee('bc-recipes/export');
        $download = $this->actingAs($admin)->get('/bc-recipes/export?item=ZJ1');
        $download->assertOk();
        $this->assertStringContainsString('.xlsx', (string) $download->headers->get('content-disposition'));
    }
}
