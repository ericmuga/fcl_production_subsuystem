<?php

namespace Tests\Feature;

use App\Services\BcPlans\BcStaging;
use App\Services\BcPlans\SqlPlanSource;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** BC v23+ keeps extension fields in one companion table ("...$ext", "<field>$<app id>"); older versions in their own. */
class BcExtensionFieldsTest extends TestCase
{
    use DatabaseTransactions;

    private const BASE = '11111111-1111-1111-1111-111111111111';
    private const EXT = '22222222-2222-2222-2222-222222222222';

    private function config(): array
    {
        return ['connection' => config('database.default'), 'company' => 'ZZEXT', 'base_app_id' => self::BASE, 'ext_app_id' => self::EXT, 'locations' => []];
    }

    private function orders(): string
    {
        $table = '[ZZEXT$Production Order$' . self::BASE . ']';
        DB::unprepared("CREATE TABLE {$table} ([Status] int NOT NULL, [No_] nvarchar(20) NOT NULL, PRIMARY KEY ([Status], [No_]))");
        DB::unprepared("INSERT {$table} VALUES (3, 'OPEN1'), (3, 'NOTPUSHED'), (3, 'CLOSED1')");
        return $table;
    }

    public function test_fields_in_the_companion_table_are_found()
    {
        $this->orders();
        $ext = '[ZZEXT$Production Order$' . self::BASE . '$ext]';
        // A field of the same name from another extension must not be taken for ours.
        DB::unprepared("CREATE TABLE {$ext} ([Status] int NOT NULL, [No_] nvarchar(20) NOT NULL,
            [WMS Plan Status$" . self::EXT . '] int NOT NULL, [WMS Plan Status$99999999-9999-9999-9999-999999999999] int NOT NULL)');
        DB::unprepared("INSERT {$ext} VALUES (3, 'OPEN1', 1, 2), (3, 'NOTPUSHED', 0, 1), (3, 'CLOSED1', 2, 1)");
        $this->assertTrue((new SqlPlanSource($this->config()))->publishedMode());
        $staging = new BcStaging($this->config());
        $this->assertSame(['open', null, 'closed'], [$staging->planState('OPEN1'), $staging->planState('NOTPUSHED'), $staging->planState('CLOSED1')]);
    }

    public function test_fields_in_the_extensions_own_table_are_found()
    {
        $this->orders();
        $own = '[ZZEXT$Production Order$' . self::EXT . ']';
        DB::unprepared("CREATE TABLE {$own} ([Status] int NOT NULL, [No_] nvarchar(20) NOT NULL, [WMS Plan Status] int NOT NULL)");
        DB::unprepared("INSERT {$own} VALUES (3, 'OPEN1', 1), (3, 'NOTPUSHED', 0), (3, 'CLOSED1', 2)");
        $this->assertTrue((new SqlPlanSource($this->config()))->publishedMode());
        $staging = new BcStaging($this->config());
        $this->assertSame(['open', null, 'closed'], [$staging->planState('OPEN1'), $staging->planState('NOTPUSHED'), $staging->planState('CLOSED1')]);
    }

    public function test_without_the_fields_it_stays_in_pilot_mode()
    {
        $this->orders();
        $this->assertFalse((new SqlPlanSource($this->config()))->publishedMode());
        $this->assertSame('open', (new BcStaging($this->config()))->planState('NOTPUSHED'));
    }
}
