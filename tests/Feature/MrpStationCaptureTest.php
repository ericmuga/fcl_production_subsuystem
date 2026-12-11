<?php

namespace Tests\Feature;

use App\Http\Controllers\ChoppingController;
use App\Http\Controllers\CombinedOrderController;
use App\Http\Controllers\StationMeterController;
use App\Http\Controllers\ChoppingOrdersController;
use App\Models\Helpers;
use App\Services\BcPlans\PlanProcess;
use App\Services\Combined\ChoppingOrders;
use App\Services\Combined\CombinedOrders;
use App\Services\Combined\StationState;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Isolated SQLite fixtures: no live WMS or BC databases are used. */
class MrpStationCaptureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['combined.enabled' => false, 'combined.source_table' => 'station_recipes', 'production_orders.recipe_table' => 'station_recipes']);
        PlanProcess::flush();
        Schema::create('bc_plan_orders', function (Blueprint $t) {
            $t->string('plan_no')->primary();
            foreach (['item_no', 'location_code', 'bc_location_code', 'plan_date', 'process', 'status', 'description', 'uom', 'section'] as $c) {
                $t->string($c)->nullable();
            }
            $t->decimal('planned_qty')->default(100);
        });
        Schema::create('template_header', function (Blueprint $t) { $t->id(); $t->string('template_no'); });
        Schema::create('bc_plan_batches', function (Blueprint $t) { $t->string('plan_no'); $t->string('wms_status'); });
        Schema::create('template_lines', function (Blueprint $t) {
            $t->id(); $t->string('template_no'); $t->string('item_code'); $t->string('type');
        });
        Schema::create('choppings', function (Blueprint $t) {
            $t->id(); $t->string('chopping_id'); $t->string('plan_order_no')->nullable(); $t->date('workdate')->nullable();
            $t->integer('user_id')->nullable(); $t->integer('status')->default(0); $t->decimal('output_kg')->nullable(); $t->timestamps();
        });
        Schema::create('items', function (Blueprint $t) { $t->string('code'); $t->string('description'); });
        Schema::create('station_recipes', function (Blueprint $t) {
            $t->id();
            foreach (['process', 'recipe', 'output_item', 'output_item_location', 'output_item_dec', 'output_item_uom',
                'input_item', 'input_item_desc', 'input_item_uom', 'input_item_location'] as $c) { $t->string($c); }
            $t->decimal('batch_size'); $t->decimal('input_item_qt_per');
        });
        DB::table('template_header')->insert(['template_no' => 'CHOP']);
        DB::table('template_lines')->insert(['template_no' => 'CHOP', 'item_code' => 'GMASS', 'type' => 'Output']);
        Schema::create('combined_orders', function (Blueprint $t) {
            $t->id(); $t->string('plan_no'); $t->string('status');
            $t->string('recipe_code')->nullable(); $t->date('plan_date')->nullable(); $t->date('production_date')->nullable();
            $t->decimal('input_kg')->default(0); $t->decimal('output_kg')->default(0);
        });
        Schema::create('combined_recipes', function (Blueprint $t) {
            $t->string('code');
            foreach (['description', 'filled_item', 'packed_from', 'steps', 'packed_item', 'status', 'issues'] as $c) { $t->string($c)->nullable(); }
            $t->decimal('mass_qty')->default(80); $t->decimal('batch_size')->default(80);
        });
        Schema::create('combined_order_batches', function (Blueprint $t) { $t->integer('order_id'); });
        Schema::create('station_meter_readings', function (Blueprint $t) {
            $t->id(); $t->string('station'); $t->integer('order_id'); $t->string('plan_no')->nullable();
            $t->string('machine'); $t->decimal('starting_value')->nullable(); $t->decimal('ending_value')->nullable();
            $t->integer('user_id'); $t->timestamps(); $t->unique(['station', 'order_id']);
        });
        config(['bc_plan.sql' => ['connection' => 'sqlite', 'company' => 'Fixture', 'base_app_id' => 'base']]);
        Schema::create('Fixture$Prod_ Order Routing Line$base', function (Blueprint $t) {
            $t->string('Prod_ Order No_'); $t->integer('Type'); $t->integer('Status');
            $t->string('Operation No_'); $t->string('No_'); $t->string('Description');
        });
    }

    private function plan(string $no, string $process = 'Chopping', string $date = '2026-12-11', string $status = 'open'): void
    {
        DB::table('bc_plan_orders')->insert(['plan_no' => $no, 'process' => $process, 'item_no' => $process === 'Packing' ? 'JPACK' : 'GMASS',
            'location_code' => '2055', 'bc_location_code' => '2055', 'plan_date' => $date, 'status' => $status, 'planned_qty' => 100]);
    }

    public function test_chopping_choices_obey_workdate_and_track_completion_and_cancellation(): void
    {
        $this->plan('TODAY'); $this->plan('OTHER', date: '2026-12-10'); $this->plan('CANCELLED', status: 'withdrawn');
        $service = new ChoppingOrders();
        $rows = $service->choices('2026-12-11', false)->keyBy('plan_no');
        $this->assertCount(2, $rows);
        $this->assertSame('planned', $rows['TODAY']->state);
        $this->assertSame('cancelled', $rows['CANCELLED']->state);
        DB::table('choppings')->insert(['chopping_id' => 'CHOP-1', 'plan_order_no' => 'TODAY', 'status' => 0]);
        $this->assertSame('in_progress', $service->choices('2026-12-11', false)->firstWhere('plan_no', 'TODAY')->state);
        DB::table('choppings')->update(['status' => 1, 'output_kg' => 100]);
        $this->assertSame('completed', $service->choices('2026-12-11', false)->firstWhere('plan_no', 'TODAY')->state);
    }

    public function test_packing_bom_derivation_is_optional_and_preserves_each_source_plan(): void
    {
        foreach ([['Packing', 'JPACK', 'GFILL'], ['Stuffing', 'GFILL', 'GMASS'], ['Chopping', 'GMASS', 'HMEAT']] as [$process, $out, $in]) {
            DB::table('station_recipes')->insert(['process' => $process, 'recipe' => $process, 'output_item' => $out,
                'output_item_location' => '2055', 'output_item_dec' => $out, 'output_item_uom' => 'KG', 'batch_size' => 100,
                'input_item' => $in, 'input_item_desc' => $in, 'input_item_uom' => 'KG', 'input_item_location' => '2055', 'input_item_qt_per' => 100]);
        }
        $this->plan('PACK-A', 'Packing'); $this->plan('PACK-B', 'Packing');
        $service = new ChoppingOrders();
        $this->assertCount(0, $service->choices('2026-12-11', false));
        $rows = $service->choices('2026-12-11', true);
        $this->assertCount(2, $rows);
        $this->assertSame(['PACK-A', 'PACK-B'], $rows->pluck('plan_no')->all());
        $this->assertEquals([100, 100], $rows->pluck('quantity')->all());
        $this->plan('MASS', 'Chopping');
        $this->assertSame(['MASS'], $service->choices('2026-12-11', true)->pluck('plan_no')->all(), 'Explicit upstream orders prevent double planning.');
    }

    public function test_starting_run_requires_a_valid_plan_and_persists_its_workdate(): void
    {
        $this->plan('BACK', date: '2026-12-10');
        Auth::shouldReceive('id')->once()->andReturn(7);
        $request = Request::create('/v2/chopping/make/run', 'POST', ['plan' => 'BACK', 'workdate' => '2026-12-10', 'template_no' => 'CHOP']);
        $result = (new ChoppingController())->makeChoppingRun($request, new Helpers());
        $this->assertSame(200, $result->status());
        $run = DB::table('choppings')->first();
        $this->assertSame('BACK', $run->plan_order_no);
        $this->assertSame('2026-12-10', $run->workdate);
    }

    public function test_cancelled_plan_cannot_start_a_run(): void
    {
        $this->plan('CANCELLED', status: 'withdrawn');
        $this->expectException(HttpException::class);
        (new ChoppingController())->makeChoppingRun(Request::create('/', 'POST', ['plan' => 'CANCELLED', 'workdate' => '2026-12-11', 'template_no' => 'CHOP']), new Helpers());
    }

    public function test_posted_run_rejects_more_weights(): void
    {
        DB::table('choppings')->insert(['chopping_id' => 'CHOP-1', 'status' => 1, 'created_at' => now()]);
        $this->expectException(HttpException::class);
        (new ChoppingController())->saveChoppingWeights(Request::create('/', 'POST', ['batch' => 'CHOP-1', 'product' => 'GMASS', 'net' => 1]));
    }

    public function test_station_status_cards_and_sql_filters_agree(): void
    {
        foreach (['pending', 'stuffed', 'closed', 'cancelled'] as $state) {
            foreach (['stuffing', 'packing'] as $station) {
                $order = (object) ['status' => $state, 'input_kg' => $state === 'pending' ? 0 : 80, 'output_kg' => 0];
                $sql = StationState::sql($station);
                $row = DB::selectOne("SELECT $sql AS state FROM (SELECT ? AS status, ? AS input_kg, ? AS output_kg) o", [$state, $order->input_kg, $order->output_kg]);
                $this->assertSame(StationState::of($order, $station), $row->state);
            }
        }
    }

    private function meterRequest(array $data): Request
    {
        $request = Request::create('/', 'POST', $data);
        $request->setUserResolver(fn() => (object) ['id' => 7]);
        return $request;
    }

    private function meterFixture(): void
    {
        $this->plan('METER');
        DB::table('combined_orders')->insert(['id' => 1, 'plan_no' => 'METER', 'status' => 'pending']);
        DB::table('Fixture$Prod_ Order Routing Line$base')->insert(['Prod_ Order No_' => 'METER', 'Type' => 1, 'Status' => 3,
            'Operation No_' => '10', 'No_' => 'MC1', 'Description' => 'Machine one']);
        DB::table('station_meter_readings')->insert(['station' => 'packing', 'order_id' => 99, 'machine' => 'MC1',
            'starting_value' => 5, 'ending_value' => 10, 'user_id' => 7]);
    }

    public function test_machine_reading_matches_previous_order_and_updates_without_duplicates(): void
    {
        $this->meterFixture();
        $controller = new StationMeterController();
        $request = $this->meterRequest(['machine' => 'MC1', 'starting_value' => 10, 'ending_value' => 20]);
        $controller->save($request, 'stuffing', 1);
        $controller->save($request, 'stuffing', 1);
        $this->assertSame(2, DB::table('station_meter_readings')->count());
        $this->assertEquals(20, DB::table('station_meter_readings')->where('station', 'stuffing')->value('ending_value'));
    }

    public function test_machine_reading_rejects_mismatched_start(): void
    {
        $this->meterFixture();
        $this->expectException(HttpException::class);
        (new StationMeterController())->save($this->meterRequest(['machine' => 'MC1', 'starting_value' => 9]), 'stuffing', 1);
    }

    public function test_posted_order_rejects_machine_readings(): void
    {
        $this->meterFixture();
        DB::table('combined_orders')->where('id', 1)->update(['status' => 'closed']);
        $this->expectException(HttpException::class);
        (new StationMeterController())->save($this->meterRequest(['machine' => 'MC1', 'starting_value' => 10]), 'stuffing', 1);
    }

    public function test_machine_must_belong_to_bc_order_routing(): void
    {
        $this->meterFixture();
        $this->expectException(HttpException::class);
        (new StationMeterController())->save($this->meterRequest(['machine' => 'OTHER', 'starting_value' => 10]), 'stuffing', 1);
    }

    public function test_existing_open_run_can_be_attached_once_to_the_selected_plan(): void
    {
        $this->plan('ATTACH');
        $id = DB::table('choppings')->insertGetId(['chopping_id' => 'CHOP-1', 'status' => 0, 'created_at' => now()]);
        $request = Request::create('/', 'POST', ['plan' => 'ATTACH', 'template' => 'CHOP', 'workdate' => '2026-12-11']);
        (new ChoppingOrdersController())->attach($request, $id, new ChoppingOrders());
        $this->assertSame('ATTACH', DB::table('choppings')->where('id', $id)->value('plan_order_no'));
        $this->expectException(HttpException::class);
        (new ChoppingOrdersController())->attach($request, $id, new ChoppingOrders());
    }

    public function test_station_cards_count_the_selected_workdate_before_applying_status_filter(): void
    {
        DB::table('combined_recipes')->insert(['code' => 'R', 'packed_from' => '2055']);
        foreach (['pending', 'stuffed', 'closed', 'cancelled'] as $state) {
            DB::table('combined_orders')->insert(['plan_no' => $state, 'recipe_code' => 'R', 'status' => $state,
                'plan_date' => '2026-12-10', 'production_date' => '2026-12-11']);
        }
        DB::table('combined_orders')->insert(['plan_no' => 'OTHER', 'recipe_code' => 'R', 'status' => 'pending', 'plan_date' => '2026-12-11']);
        $controller = new CombinedOrderController(new CombinedOrders());
        $method = new \ReflectionMethod($controller, 'station');
        [$query, $filter] = $method->invoke($controller, Request::create('/', 'GET', ['workdate' => '2026-12-10', 'status' => 'cancelled']), 'stuffing');
        $this->assertSame(['planned' => 1, 'in_progress' => 0, 'completed' => 2, 'cancelled' => 1], $filter['stats']);
        $this->assertSame(['cancelled'], $query->get()->pluck('plan_no')->all());
        $html = view('combined._station_stats', ['filter' => $filter, 'station' => 'stuffing'])->render();
        $this->assertStringContainsString('Backdated order', $html);
        $this->assertStringContainsString('workdate=2026-12-10', $html);
    }

    public function test_chopping_capture_keeps_completion_controls_and_has_plan_stats(): void
    {
        $this->actingAs(new \App\Models\User(['id' => 7, 'username' => 'station-test']));
        $html = view('chopping.weigh', [
            'errors' => new \Illuminate\Support\ViewErrorBag(),
            'title' => 'Chopping', 'workdate' => '2026-12-12', 'derive' => false, 'status' => 'all',
            'stats' => collect(['planned' => 1]), 'meterRuns' => collect(), 'unlinkedRuns' => collect(),
            'selectedPlan' => (object) ['plan_no' => 'TEST', 'item_no' => 'GMASS', 'quantity' => 100, 'state' => 'planned', 'template' => 'CHOP'],
            'templates' => collect([(object) ['template_no' => 'CHOP', 'template_output' => 'Mass', 'template_name' => 'Chop mass']]),
            'vessels' => collect(), 'scale_configs' => ['Fresh' => (object) ['comport' => 'COM1', 'tareweight' => 40, 'ip_address' => '127.0.0.1'], 'Continentals' => (object) ['comport' => 'COM2', 'tareweight' => 40, 'ip_address' => '127.0.0.1']],
        ])->render();
        $this->assertStringContainsString('id="stopModal"', $html);
        $this->assertStringContainsString('Postdated order', $html);
        $this->assertStringContainsString('Cancelled', $html);
        $this->assertStringContainsString('plan: "TEST"', $html);
        $this->assertStringNotContainsString('Closed Chopping Runs Registry', $html);
    }

    public function test_pushed_packing_plan_is_visible_when_its_combined_recipe_is_excluded(): void
    {
        $this->plan('PUSHED', 'Packing', '2026-12-14');
        $this->plan('OTHER-DAY', 'Packing', '2026-12-15');
        $this->plan('CHOPPING', 'Chopping', '2026-12-14');
        DB::table('combined_recipes')->insert(['code' => 'EXCLUDED', 'packed_item' => 'JPACK', 'status' => 'excluded', 'issues' => 'Legacy generation exclusion']);
        DB::table('bc_plan_batches')->insert(['plan_no' => 'PUSHED', 'wms_status' => 'pending']);
        $service = new \App\Services\Combined\StandalonePackingPlans();
        $rows = $service->forDay('2026-12-14');
        $this->assertSame(['PUSHED'], $rows->pluck('plan_no')->all());
        $this->assertSame('planned', $rows->first()->capture_state);
        $this->assertSame(1, $rows->first()->batch_count);
        $html = view('combined._packing_plans', ['packingPlans' => $rows])->render();
        $this->assertStringContainsString('PUSHED', $html);
        $this->assertStringContainsString('Legacy generation exclusion', $html);
        $controller = new CombinedOrderController(new CombinedOrders());
        [, $filter] = (new \ReflectionMethod($controller, 'station'))->invoke($controller, Request::create('/', 'GET', ['workdate' => '2026-12-14']), 'packing');
        $this->assertSame(1, $filter['stats']['planned']);
        DB::table('combined_orders')->insert(['plan_no' => 'PUSHED', 'status' => 'pending']);
        $this->assertCount(0, $service->forDay('2026-12-14'), 'A combined plan must not appear twice.');
    }
}
