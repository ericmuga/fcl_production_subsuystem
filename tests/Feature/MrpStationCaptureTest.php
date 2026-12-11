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
            $t->decimal('executed_qty')->default(0);
        });
        Schema::create('template_header', function (Blueprint $t) { $t->id(); $t->string('template_no'); });
        Schema::create('bc_plan_batches', function (Blueprint $t) {
            $t->id(); $t->string('plan_no'); $t->string('wms_status'); $t->string('batch_code')->nullable();
            $t->integer('batch_no')->default(1); $t->decimal('quantity_base')->default(80); $t->string('wms_order_no')->nullable(); $t->timestamps();
        });
        Schema::create('template_lines', function (Blueprint $t) {
            $t->id(); $t->string('template_no'); $t->string('item_code'); $t->string('type');
        });
        Schema::create('choppings', function (Blueprint $t) {
            $t->id(); $t->string('chopping_id'); $t->string('plan_order_no')->nullable(); $t->date('workdate')->nullable();
            $t->integer('user_id')->nullable(); $t->integer('status')->default(0); $t->decimal('output_kg')->nullable(); $t->timestamps();
        });
        Schema::create('items', function (Blueprint $t) { $t->string('code'); $t->string('description'); $t->string('barcode')->nullable(); $t->boolean('blocked')->default(false); $t->decimal('qty_per_unit_of_measure')->default(1); $t->integer('unit_count_per_crate')->default(10); });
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
            $t->string('mass_item')->nullable(); $t->string('item_no')->nullable(); $t->string('batch_no')->nullable(); $t->decimal('planned_kg')->default(80);
        });
        Schema::create('combined_recipes', function (Blueprint $t) {
            $t->string('code');
            foreach (['description', 'filled_item', 'packed_from', 'steps', 'packed_item', 'status', 'issues', 'location_code', 'mass_item'] as $c) { $t->string($c)->nullable(); }
            $t->decimal('mass_qty')->default(80); $t->decimal('batch_size')->default(80);
        });
        Schema::create('combined_order_batches', function (Blueprint $t) { $t->integer('order_id'); $t->string('batch_code')->nullable(); });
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
        Schema::create('combined_settings', function (Blueprint $t) { $t->string('key'); $t->string('value'); });
        DB::table('combined_settings')->insert(['key' => 'batch_multiple', 'value' => '1']);
        (require base_path('database/migrations/2026_12_11_120000_create_upstream_station_orders.php'))->up();
        Schema::create('idt_transfers', function (Blueprint $t) {
            $t->id();
            foreach (['product_code', 'output_item', 'batch_no', 'location_code', 'transfer_from', 'filter1', 'chiller_code', 'description', 'order_no'] as $c) { $t->string($c)->nullable(); }
            foreach (['total_weight', 'receiver_total_weight'] as $c) { $t->decimal($c, 18, 5)->default(0); }
            foreach (['total_crates', 'full_crates', 'incomplete_crate_pieces', 'total_pieces', 'transfer_type', 'user_id', 'received_by'] as $c) { $t->integer($c)->nullable(); }
            $t->timestamps();
        });
        (require base_path('database/migrations/2026_12_11_140000_add_optional_capture_shifts.php'))->up();
        (require base_path('database/migrations/2026_12_11_160000_create_chopping_stuffing_receipts.php'))->up();
        Schema::create('combined_order_weighings', function (Blueprint $t) {
            $t->id(); $t->integer('order_id'); $t->integer('idt_transfer_id')->nullable(); $t->string('role'); $t->timestamps();
        });
        (require base_path('database/migrations/2026_12_11_180000_create_station_order_links.php'))->up();
        Schema::table('idt_transfers', fn(Blueprint $t) => $t->boolean('manual_weight')->default(false));
    }

    public function test_execution_counts_local_packing_allocations_once_on_the_plan_workdate(): void
    {
        Schema::create('generated_production_orders', function (Blueprint $t) {
            $t->string('plan_order_no'); $t->string('line_type'); $t->decimal('quantity', 18, 5);
        });
        $this->plan('PACK', 'Packing', '2026-12-14');
        $this->plan('OTHER', 'Packing', '2026-12-15');
        DB::table('bc_plan_orders')->where('plan_no', 'PACK')->update(['planned_qty' => 1000, 'executed_qty' => 20]);
        DB::table('generated_production_orders')->insert([
            ['plan_order_no' => 'PACK', 'line_type' => 'output', 'quantity' => 50],
            ['plan_order_no' => 'PACK', 'line_type' => 'consumption', 'quantity' => 200],
        ]);
        // Two incoming batches share one physical IDT; a later partial IDT adds output.
        foreach ([['PACK', 1, 'local', 1, 75.5], ['PACK', 1, 'local', 2, 75.5],
            ['PACK', 2, 'local', 1, 25], ['PACK', 3, 'combined', 3, 50],
            ['OTHER', 4, 'local', 4, 500]] as [$plan, $transfer, $kind, $incoming, $kg]) {
            DB::table('packing_plan_transfers')->insert(['plan_no' => $plan, 'transfer_id' => $transfer,
                'incoming_kind' => $kind, 'incoming_id' => $incoming, 'batch_codes' => '[]',
                'quantity_kg' => $kg, 'created_at' => '2026-12-11 12:00:00']);
        }
        $service = new \App\Services\BcPlans\PlanReports();
        $rows = $service->execution('2026-12-14', '2026-12-14', null, 'JPACK', null, true);
        $this->assertCount(1, $rows);
        $this->assertSame('2026-12-14', $rows[0]['date']);
        $this->assertEquals(226, $rows[0]['posted_wms']);
        $this->assertEquals(774, $rows[0]['remaining']);
        $this->assertEquals(22.6, $rows[0]['rate_wms']);
        $this->assertEquals(20, $rows[0]['posted_bc']);
        $this->assertEquals(2, $rows[0]['rate_bc']);
        $this->assertSame([], $service->execution('2026-12-11', '2026-12-11', null, 'JPACK'));
    }

    public function test_stuffing_yield_follows_planned_receipts_and_allocated_partial_output(): void
    {
        Schema::create('generated_production_orders', function (Blueprint $t) {
            foreach (['transaction_date', 'process', 'weighed_item', 'batch_no', 'packed_item', 'line_type', 'item_no', 'location_code'] as $c) { $t->string($c)->nullable(); }
            $t->integer('idt_transfer_id')->nullable(); $t->decimal('net_weight'); $t->decimal('quantity');
        });
        DB::table('items')->insert(['code' => 'JPACK', 'description' => 'Packed product']);
        $this->plan('PACK', 'Packing', '2026-12-14');
        foreach ([100, 100, 40, 0] as $i => $kg) {
            $id = DB::table('upstream_orders')->insertGetId(['process' => 'Stuffing', 'source_key' => 'fixture:'.$i,
                'plan_no' => 'PACK', 'workdate' => '2026-12-14', 'item_no' => 'FILLED', 'recipe_code' => 'R',
                'batch_no' => 'B'.$i, 'batch_codes' => '[]', 'planned_kg' => 80, 'input_kg' => $kg,
                'status' => 'in_progress', 'created_by' => 1]);
            if ($i < 2) {
                foreach ([60, 15.5] as $n => $output) {
                    DB::table('packing_plan_transfers')->insert(['plan_no' => 'PACK', 'transfer_id' => $n + 1,
                        'incoming_kind' => 'local', 'incoming_id' => $id, 'batch_codes' => '[]',
                        'quantity_kg' => $output, 'created_at' => '2026-12-11 12:00:00']);
                }
            }
        }
        $service = new \App\Services\BcPlans\PlanReports();
        $rows = $service->yields('2026-12-14', '2026-12-14', '2055', 'JPACK', 'stuffing', true);
        $this->assertCount(1, $rows);
        $r = $rows[0];
        $this->assertSame('2026-12-14', $r['date']);
        $this->assertEquals(3, $r['batches']);
        $this->assertEquals(240, $r['input_kg']);
        $this->assertEquals(200, $r['measured_in_kg']);
        $this->assertEquals(151, $r['output_kg']);
        $this->assertEquals(75.5, $r['yield']);
        $this->assertEquals(1, $r['waiting']);
        $this->assertEquals(40, $r['waiting_kg']);
        $this->assertNull($r['recipe_yield']);
        $this->assertSame([], $service->yields('2026-12-11', '2026-12-11', null, null, 'stuffing'));
        $this->assertSame([], $service->yields('2026-12-14', '2026-12-14', 'OTHER', null, 'stuffing'));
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
        $this->assertSame(['planned' => 1, 'in_progress' => 1, 'completed' => 1, 'cancelled' => 1], $filter['stats']);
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
        if (getenv('MRP_CHOPPING_HTML')) { file_put_contents(getenv('MRP_CHOPPING_HTML'), $html); }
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

    private function upstreamFixture(int $batches = 4): \Illuminate\Support\Collection
    {
        $this->plan('PACK', 'Packing', '2026-12-14');
        DB::table('bc_plan_orders')->where('plan_no', 'PACK')->update(['planned_qty' => $batches * 80, 'uom' => 'KG', 'description' => 'Sausage']);
        DB::table('combined_recipes')->insert(['code' => 'PACK-RECIPE', 'packed_item' => 'JPACK', 'filled_item' => 'GFILL',
            'mass_item' => 'GMASS', 'status' => 'excluded', 'location_code' => '3535', 'mass_qty' => 80, 'batch_size' => 80]);
        DB::table('items')->insert(['code' => 'JPACK', 'description' => 'Sausage', 'qty_per_unit_of_measure' => 1, 'unit_count_per_crate' => 10]);
        for ($i = 1; $i <= $batches; $i++) {
            DB::table('bc_plan_batches')->insert(['plan_no' => 'PACK', 'batch_code' => 'PACK-'.$i, 'batch_no' => $i, 'quantity_base' => 80, 'wms_status' => 'pending']);
        }
        $service = new \App\Services\Combined\UpstreamOrders();
        $this->assertSame($batches, $service->stuffing('2026-12-14', 7)['created']);
        $this->assertSame(0, $service->stuffing('2026-12-14', 7)['created'], 'Generation must be repeatable without duplicates.');
        return $service->listing('Stuffing', '2026-12-14');
    }

    private function plannedTransfer(array $incoming, int $crates, bool $more = false): array
    {
        return ['plan_no' => 'PACK', 'incoming' => $incoming, 'for_export' => '0', 'chiller_code' => 'CH1',
            'total_crates' => $crates, 'full_crates' => $crates, 'incomplete_pieces' => 0, 'more_transfers' => $more];
    }

    public function test_two_80kg_batches_can_be_weighed_and_packed_as_one_160kg_entry(): void
    {
        $rows = $this->upstreamFixture();
        $ids = $rows->take(2)->pluck('id')->all();
        $service = new \App\Services\Combined\UpstreamOrders();
        $service->weigh($ids, 160, 7);
        $this->assertEquals([80, 80], DB::table('upstream_orders')->whereIn('id', $ids)->pluck('input_kg')->all());
        $keys = array_map(fn($id) => 'local:'.$id, $ids);
        $capture = new \App\Services\Combined\PackingTransferCapture();
        $context = $capture->context('PACK');
        $this->assertSame($keys, $context['selected'], 'Two ready batches are selected by default.');
        $result = $capture->save($this->plannedTransfer($keys, 16), 7);
        $this->assertTrue($result['completed']);
        $this->assertEquals(160, DB::table('idt_transfers')->where('id', $result['transfer_id'])->value('total_weight'));
        $this->assertSame(2, DB::table('packing_plan_transfers')->where('transfer_id', $result['transfer_id'])->count());
        $this->assertSame(2, DB::table('upstream_orders')->where('process', 'Stuffing')->where('status', 'completed')->count());
        $this->assertSame(2, DB::table('bc_plan_batches')->where('wms_status', 'completed')->count());
        $this->assertSame(2, DB::table('bc_plan_batches')->where('wms_status', 'pending')->count());
    }

    public function test_single_batch_and_partial_packing_keep_the_correct_order_open(): void
    {
        $rows = $this->upstreamFixture(2);
        $id = $rows->first()->id;
        (new \App\Services\Combined\UpstreamOrders())->weigh([$id], 80, 7);
        $capture = new \App\Services\Combined\PackingTransferCapture();
        $first = $capture->save($this->plannedTransfer(['local:'.$id], 4, true), 7);
        $this->assertFalse($first['completed']);
        $this->assertSame('in_progress', DB::table('upstream_orders')->where('id', $id)->value('status'));
        $capture->save($this->plannedTransfer(['local:'.$id], 4) + ['packing_group' => $first['packing_group']], 7);
        $this->assertEquals(80, DB::table('upstream_orders')->where('id', $id)->value('output_kg'));
        $this->assertSame('completed', DB::table('upstream_orders')->where('id', $id)->value('status'));
        $this->assertSame('planned', DB::table('upstream_orders')->where('id', $rows->last()->id)->value('status'));
    }

    public function test_stuffing_rejects_weighing_more_than_the_selected_plan_batches(): void
    {
        $rows = $this->upstreamFixture(2);
        $this->expectException(HttpException::class);
        (new \App\Services\Combined\UpstreamOrders())->weigh($rows->pluck('id')->all(), 161, 7);
    }

    public function test_packing_cannot_reuse_a_completed_incoming_batch(): void
    {
        $rows = $this->upstreamFixture(1);
        $id = $rows->first()->id;
        (new \App\Services\Combined\UpstreamOrders())->weigh([$id], 80, 7);
        $capture = new \App\Services\Combined\PackingTransferCapture();
        $data = $this->plannedTransfer(['local:'.$id], 8);
        $capture->save($data, 7);
        $this->expectException(HttpException::class);
        $capture->save($data, 7);
    }

    public function test_chopping_is_generated_from_stuffing_in_pairs_with_original_bc_batch_links(): void
    {
        $this->upstreamFixture();
        $service = new \App\Services\Combined\UpstreamOrders();
        $this->assertSame(2, $service->chopping('2026-12-14', 2, 7));
        $this->assertSame(0, $service->chopping('2026-12-14', 2, 7));
        $orders = $service->listing('Chopping', '2026-12-14');
        $this->assertEquals([160, 160], $orders->pluck('planned_kg')->all());
        $this->assertSame(['PACK-1', 'PACK-2'], json_decode($orders->first()->batch_codes, true));
        $choices = (new ChoppingOrders())->choices('2026-12-14', false);
        $this->assertCount(2, $choices);
        $local = $choices->first();
        Auth::shouldReceive('id')->once()->andReturn(7);
        $response = (new ChoppingController())->makeChoppingRun(Request::create('/', 'POST', ['plan' => 'PACK', 'template_no' => 'CHOP',
            'workdate' => '2026-12-14', 'upstream' => $local->upstream_order_id]), new Helpers());
        $this->assertSame(200, $response->status());
        $this->assertEquals($local->upstream_order_id, DB::table('choppings')->value('upstream_order_id'));
    }

    public function test_planned_packing_renders_the_existing_idt_form_with_batch_selection(): void
    {
        $rows = $this->upstreamFixture(2);
        (new \App\Services\Combined\UpstreamOrders())->weigh($rows->pluck('id')->all(), 160, 7);
        $this->actingAs(new \App\Models\User(['id' => 7, 'username' => 'station-test']));
        $context = (new \App\Services\Combined\PackingTransferCapture())->context('PACK');
        $html = view('sausage.idt', ['title' => 'Planned Packing', 'filter' => '', 'packingContext' => $context,
            'transfer_lines' => collect(), 'items' => DB::table('items')->get(), 'helpers' => new Helpers(), 'errors' => new \Illuminate\Support\ViewErrorBag()])->render();
        $this->assertStringContainsString('id="form-save-batch"', $html);
        $this->assertStringContainsString('name="incoming[]"', $html);
        $this->assertStringContainsString('name="more_transfers"', $html);
        $this->assertStringContainsString('Machine readings (optional)', $html);
        $this->assertStringContainsString('PACK-1', $html);
        $this->assertStringContainsString('PACK-2', $html);
        $dom = new \DOMDocument();
        @$dom->loadHTML($html);
        $this->assertFalse($dom->getElementById('capture_shift')->hasAttribute('required'));
        $this->assertSame('collapse', $dom->getElementById('packing-plan-statistics')->getAttribute('class'));
        $this->assertSame('collapse', $dom->getElementById('idt-weighed-entries')->getAttribute('class'));
        if (getenv('MRP_CAPTURE_HTML')) { file_put_contents(getenv('MRP_CAPTURE_HTML'), $html); }
    }

    public function test_optional_shifts_are_saved_per_stuffing_and_packing_entry(): void
    {
        $rows = $this->upstreamFixture(1);
        (new \App\Services\Combined\UpstreamOrders())->weigh([$rows->first()->id], 80, 7, 'DAY');
        $this->assertSame('DAY', DB::table('idt_transfers')->value('shift'));
        $data = $this->plannedTransfer(['local:'.$rows->first()->id], 8) + ['shift' => 'NIGHT'];
        $result = (new \App\Services\Combined\PackingTransferCapture())->save($data, 7);
        $this->assertSame('NIGHT', DB::table('idt_transfers')->where('id', $result['transfer_id'])->value('shift'));
    }

    public function test_stuffing_capture_has_optional_shift_and_collapsed_weighed_entries(): void
    {
        $list = $this->upstreamFixture(2);
        $this->actingAs(new \App\Models\User(['id' => 7, 'username' => 'station-test']));
        $html = view('combined.upstream_stuffing', ['list' => $list, 'selected' => $list, 'workdate' => '2026-12-14',
            'stats' => $list->countBy('status'), 'scale' => (object) ['tareweight' => 40], 'weighedEntries' => collect(),
            'title' => 'Stuffing capture', 'errors' => new \Illuminate\Support\ViewErrorBag()])->render();
        $dom = new \DOMDocument();
        @$dom->loadHTML($html);
        $this->assertFalse($dom->getElementById('capture_shift')->hasAttribute('required'));
        $this->assertSame('collapse', $dom->getElementById('upstream-weighed-entries')->getAttribute('class'));
        $this->assertSame('collapse', $dom->getElementById('upstream-stuffing-statistics')->getAttribute('class'));
        if (getenv('MRP_STUFFING_HTML')) { file_put_contents(getenv('MRP_STUFFING_HTML'), $html); }
    }

    private function completedChoppingFixture(float $kg = 214.98): int
    {
        $this->upstreamFixture(4);
        $service = new \App\Services\Combined\UpstreamOrders();
        $service->chopping('2026-12-14', 2, 7);
        $chop = $service->listing('Chopping', '2026-12-14')->first();
        DB::table('upstream_orders')->where('id', $chop->id)->update(['output_kg' => $kg, 'status' => 'completed']);
        return DB::table('choppings')->insertGetId(['chopping_id' => 'CHOP-1', 'plan_order_no' => 'PACK', 'workdate' => '2026-12-14',
            'upstream_order_id' => $chop->id, 'status' => 1, 'output_kg' => $kg, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_completed_chopping_is_visible_for_receipt_with_the_existing_stuffing_batch_ids(): void
    {
        $id = $this->completedChoppingFixture();
        $source = (new \App\Services\Combined\ChoppingHandoff())->sources()->first();
        $this->assertEquals($id, $source->run_row_id);
        $this->assertSame('2026-12-14', $source->workdate);
        $this->assertEquals(160, $source->planned_kg);
        $this->assertEquals(214.98, $source->available_kg);
        $this->assertSame(['14M1', '14M2'], $source->targets->pluck('batch_no')->all());
        $this->assertCount(0, (new \App\Services\Combined\ChoppingHandoff())->sources('2026-12-11'));
        $choice = (new ChoppingOrders())->choices('2026-12-14', false)->first();
        $this->assertEquals(160, $choice->quantity, 'Planned quantity must not become zero when completed.');
        $this->assertEquals(0, $choice->remaining_kg);
    }

    public function test_chopping_receipt_fulfils_selected_stuffing_batches_and_makes_them_available_for_packing(): void
    {
        $id = $this->completedChoppingFixture();
        $handoff = new \App\Services\Combined\ChoppingHandoff();
        $source = $handoff->sources()->first();
        $handoff->receive($id, $source->targets->pluck('key')->all(), 160, 7, 'DAY', true);
        $this->assertEquals(160, DB::table('chopping_stuffing_receipts')->sum('quantity_kg'));
        $this->assertCount(0, $handoff->sources(), 'A received order moves out of the available list, even if a quantity remains.');
        $this->assertEquals(54.98, $handoff->linked()->first()->available_kg);
        $context = (new \App\Services\Combined\PackingTransferCapture())->context('PACK');
        $this->assertEquals(160, $context['chosen']->sum('input_kg'));
        $this->assertSame(['14M1', '14M2'], $context['chosen']->pluck('batch_no')->all());
        (new \App\Services\Combined\PackingTransferCapture())->save($this->plannedTransfer($context['selected'], 16), 7);
        $this->assertSame(2, DB::table('upstream_orders')->where('process', 'Stuffing')->where('status', 'completed')->count());
    }

    public function test_receipt_rejects_batch_ids_from_another_chopping_group(): void
    {
        $id = $this->completedChoppingFixture();
        $this->expectException(HttpException::class);
        (new \App\Services\Combined\ChoppingHandoff())->receive($id, ['local:3'], 80, 7);
    }

    public function test_completed_output_cannot_be_received_twice(): void
    {
        $id = $this->completedChoppingFixture(80);
        $handoff = new \App\Services\Combined\ChoppingHandoff();
        $key = $handoff->sources()->first()->targets->first()->key;
        $handoff->receive($id, [$key], 80, 7);
        $this->assertCount(0, $handoff->sources());
        $this->expectException(HttpException::class);
        $handoff->receive($id, [$key], 1, 7);
    }

    public function test_existing_idt_queue_shows_pending_ready_partial_and_completed_batches(): void
    {
        $this->completedChoppingFixture();
        $capture = new \App\Services\Combined\PackingTransferCapture();
        $this->assertSame(4, $capture->queue('2026-12-14')->first()['incoming']->where('packing_state', 'pending_receipt')->count());
        $handoff = new \App\Services\Combined\ChoppingHandoff();
        $source = $handoff->sources()->first();
        $handoff->receive($source->run_row_id, $source->targets->pluck('key')->all(), 160, 7);
        $queue = $capture->queue('2026-12-14')->first();
        $this->assertCount(2, $queue['incoming']->where('packing_state', 'ready_for_packing'));
        $partial = $capture->save($this->plannedTransfer($queue['selected'], 8, true), 7);
        $this->assertCount(2, $capture->queue()->first()['incoming']->where('packing_state', 'in_progress'));
        $capture->save($this->plannedTransfer($queue['selected'], 8) + ['packing_group' => $partial['packing_group']], 7);
        $this->assertCount(2, $capture->queue()->first()['incoming']->where('packing_state', 'completed'));
        $this->assertCount(0, $capture->ready());
    }

    public function test_existing_stuffing_idt_renders_completed_chopping_with_plan_and_batch_links(): void
    {
        $id = $this->completedChoppingFixture();
        $this->actingAs(new \App\Models\User(['id' => 7, 'username' => 'station-test']));
        $sources = (new \App\Services\Combined\ChoppingHandoff())->sources();
        $source = $sources->first();
        $context = ['source' => $source, 'targets' => $source->targets, 'selected' => $source->targets, 'plan' => DB::table('bc_plan_orders')->where('plan_no', 'PACK')->first()];
        $html = view('sausage.stuffing', ['title' => 'Stuffing IDTs', 'workdate' => '2026-12-14', 'choppingSources' => $sources,
            'receiptContext' => $context, 'items' => collect([(object) ['item_code' => 'GMASS', 'description' => 'Chopped mass']]),
            'configs' => (object) ['tareweight' => 40, 'comport' => 'COM1', 'ip_address' => '127.0.0.1'], 'stuffing_transfers' => collect(),
            'recipe_outputs' => [], 'generated_orders' => collect(), 'generated_packed_items' => collect(), 'generated_processes' => collect(),
            'helpers' => new Helpers(), 'errors' => new \Illuminate\Support\ViewErrorBag()])->render();
        $this->assertStringContainsString('214.980', $html);
        $this->assertStringContainsString('160.000', $html);
        $this->assertStringContainsString('14M1, 14M2', $html);
        $this->assertStringContainsString('name="chopping_run" value="'.$id.'"', $html);
        $this->assertStringContainsString('name="targets[]" value="local:1"', $html);
        $this->assertStringContainsString('id="form-chopping-receipts"', $html);
        if (getenv('MRP_STUFFING_HTML')) { file_put_contents(getenv('MRP_STUFFING_HTML'), $html); }
    }

    public function test_existing_idt_root_shows_batch_queue_and_machine_parameters(): void
    {
        $this->upstreamFixture(2);
        $this->actingAs(new \App\Models\User(['id' => 7, 'username' => 'station-test']));
        $queue = (new \App\Services\Combined\PackingTransferCapture())->queue();
        $html = view('sausage.idt', ['title' => 'IDT', 'filter' => '', 'packingContext' => null, 'stuffingQueue' => $queue,
            'queueStats' => $queue->flatMap(fn($c) => $c['incoming'])->countBy('packing_state'), 'batchStatus' => 'all',
            'transfer_lines' => collect(), 'items' => DB::table('items')->get(), 'helpers' => new Helpers(), 'errors' => new \Illuminate\Support\ViewErrorBag()])->render();
        $this->assertStringContainsString('Pending stuffing receipt', $html);
        $this->assertStringContainsString('Completed', $html);
        $this->assertStringContainsString('Machine readings (optional)', $html);
        $this->assertStringContainsString('Starting value', $html);
        $this->assertStringContainsString('14M1', $html);
        if (getenv('MRP_CAPTURE_HTML')) { file_put_contents(getenv('MRP_CAPTURE_HTML'), $html); }
    }

    public function test_actual_chopped_output_variance_is_recorded_without_changing_plan_targets(): void
    {
        $id = $this->completedChoppingFixture();
        $handoff = new \App\Services\Combined\ChoppingHandoff();
        $source = $handoff->sources()->first();
        $handoff->receive($id, $source->targets->pluck('key')->all(), 214.98, 7);
        $this->assertCount(0, $handoff->sources());
        $this->assertEquals([107.49, 107.49], DB::table('upstream_orders')->where('process', 'Stuffing')->orderBy('id')->limit(2)->pluck('input_kg')->all());
        $this->assertEquals([80, 80], DB::table('upstream_orders')->where('process', 'Stuffing')->orderBy('id')->limit(2)->pluck('planned_kg')->all());
        $this->assertEquals(160, (new ChoppingOrders())->choices('2026-12-14', false)->first()->quantity);
    }

    public function test_existing_stuffing_post_derives_net_and_batch_links_from_the_selected_run(): void
    {
        $id = $this->completedChoppingFixture();
        Schema::create('scale_configs', function (Blueprint $t) { $t->string('section'); $t->decimal('tareweight'); });
        DB::table('scale_configs')->insert(['section' => 'stuffing', 'tareweight' => 40]);
        Auth::shouldReceive('id')->once()->andReturn(7);
        $response = (new \App\Http\Controllers\SausageController())->saveStuffingWeights(Request::create('/', 'POST', [
            'chopping_run' => $id, 'targets' => ['local:1', 'local:2'], 'reading' => 200, 'net_weight' => 9999,
            'product_code' => 'WRONG', 'batch_no' => 'WRONG', 'shift' => 'DAY', 'manual_weight' => 'on',
        ]), new Helpers());
        $this->assertTrue($response->getData()->success);
        $this->assertEquals(160, DB::table('chopping_stuffing_receipts')->sum('quantity_kg'));
        $this->assertEquals(['14M1', '14M2'], DB::table('idt_transfers')->orderBy('id')->pluck('batch_no')->all());
        $this->assertEquals(['GMASS'], DB::table('idt_transfers')->distinct()->pluck('product_code')->all());
    }

    public function test_a_stuffing_receipt_links_the_order_once_even_when_chopped_quantity_remains(): void
    {
        $id = $this->completedChoppingFixture();
        $handoff = new \App\Services\Combined\ChoppingHandoff();
        $keys = $handoff->sources()->first()->targets->pluck('key')->all();
        $handoff->receive($id, $keys, 80, 7);
        $this->assertCount(0, $handoff->sources());
        $linked = $handoff->linked()->first();
        $this->assertSame($keys, $linked->forward_keys);
        $this->assertCount(2, $linked->forward_targets);
        $this->assertEquals(134.98, $linked->available_kg, 'Residual quantity remains recorded but is not offered for a second link.');
        try { $handoff->receive($id, $keys, 80, 7); $this->fail('A second receipt should be rejected.'); }
        catch (HttpException $e) { $this->assertSame(409, $e->getStatusCode()); }
        $this->assertEquals(80, DB::table('chopping_stuffing_receipts')->sum('quantity_kg'));
        $this->assertCount(2, DB::table('idt_transfers')->get());
    }

    public function test_linked_partial_packing_cannot_start_a_second_link(): void
    {
        $rows = $this->upstreamFixture(2);
        (new \App\Services\Combined\UpstreamOrders())->weigh($rows->pluck('id')->all(), 160, 7);
        $capture = new \App\Services\Combined\PackingTransferCapture();
        $keys = $capture->context('PACK')['selected'];
        $first = $capture->save($this->plannedTransfer($keys, 8, true), 7);
        $this->assertCount(0, $capture->ready());
        $this->assertFalse($capture->context('PACK', $keys)['canCapture']);
        $this->assertTrue($capture->context('PACK', $keys, $first['packing_group'])['canCapture']);
        try { $capture->save($this->plannedTransfer($keys, 8), 7); $this->fail('An existing link cannot be created again.'); }
        catch (HttpException $e) { $this->assertSame(409, $e->getStatusCode()); }
        $final = $capture->save($this->plannedTransfer($keys, 8) + ['packing_group' => $first['packing_group']], 7);
        $this->assertSame($first['packing_group'], $final['packing_group']);
        $links = DB::table('station_order_links')->where('stage', 'stuffing_to_packing')->get();
        $this->assertCount(2, $links);
        $this->assertEquals([$first['transfer_id'], $final['transfer_id']], json_decode($links->first()->forward_refs, true));
        $this->assertNotNull($links->first()->completed_at);
        $this->assertFalse($capture->context('PACK', $keys, $first['packing_group'])['canCapture']);
    }

    public function test_existing_packing_link_cannot_be_reassigned_to_a_different_batch_selection(): void
    {
        $rows = $this->upstreamFixture(3);
        (new \App\Services\Combined\UpstreamOrders())->weigh($rows->pluck('id')->all(), 240, 7);
        $capture = new \App\Services\Combined\PackingTransferCapture();
        $keys = $rows->take(2)->map(fn($o) => 'local:'.$o->id)->all();
        $first = $capture->save($this->plannedTransfer($keys, 8, true), 7);
        $this->expectException(HttpException::class);
        $capture->save($this->plannedTransfer([$keys[0], 'local:'.$rows->last()->id], 8) + ['packing_group' => $first['packing_group']], 7);
    }

    public function test_previous_captures_are_backfilled_as_linked_without_changing_quantities(): void
    {
        $id = $this->completedChoppingFixture();
        $handoff = new \App\Services\Combined\ChoppingHandoff();
        $keys = $handoff->sources()->first()->targets->pluck('key')->all();
        $handoff->receive($id, $keys, 80, 7);
        $capture = new \App\Services\Combined\PackingTransferCapture();
        $result = $capture->save($this->plannedTransfer($keys, 8), 7);
        $before = DB::table('idt_transfers')->orderBy('id')->get()->toJson();
        $migration = require base_path('database/migrations/2026_12_11_180000_create_station_order_links.php');
        $migration->down();
        $migration->up();
        $this->assertSame($before, DB::table('idt_transfers')->orderBy('id')->get()->toJson());
        $this->assertCount(0, $handoff->sources());
        $this->assertNotNull(\App\Services\Combined\OrderLinks::find('chopping_to_stuffing', 'run', $id));
        $this->assertSame('PK-IDT-'.$result['transfer_id'], \App\Services\Combined\OrderLinks::find('stuffing_to_packing', 'local', 1)->forward_group);
        $this->assertEquals(80, DB::table('chopping_stuffing_receipts')->sum('quantity_kg'));
    }

    public function test_the_same_idt_cannot_be_received_again_at_despatch(): void
    {
        $id = DB::table('idt_transfers')->insertGetId(['product_code' => 'JPACK', 'total_weight' => 80, 'receiver_total_weight' => 80, 'received_by' => 7]);
        try {
            (new \App\Http\Controllers\DespatchController())->receiveTransfer(Request::create('/', 'POST', ['item_id' => $id, 'crates_valid' => true, 'weight' => 999]), new Helpers());
            $this->fail('Duplicate despatch receipt should be rejected.');
        } catch (HttpException $e) { $this->assertSame(409, $e->getStatusCode()); }
        $this->assertEquals(80, DB::table('idt_transfers')->where('id', $id)->value('receiver_total_weight'));
    }

    public function test_linked_lists_show_forward_orders_and_do_not_offer_them_for_a_new_link(): void
    {
        $id = $this->completedChoppingFixture();
        $handoff = new \App\Services\Combined\ChoppingHandoff();
        $keys = $handoff->sources()->first()->targets->pluck('key')->all();
        $handoff->receive($id, $keys, 160, 7);
        $capture = new \App\Services\Combined\PackingTransferCapture();
        $first = $capture->save($this->plannedTransfer($keys, 8, true), 7);
        $context = $capture->context('PACK', $keys, $first['packing_group']);
        $linkedHtml = view('sausage._linked_packing_orders', ['packingLinked' => collect([$context])])->render();
        $this->assertStringContainsString($first['packing_group'], $linkedHtml);
        $this->assertStringContainsString('Continue existing packing order', $linkedHtml);
        $this->assertStringContainsString('IDT '.$first['transfer_id'], $linkedHtml);
        $chopHtml = view('sausage._linked_chopping_receipts', ['linkedChopping' => $handoff->linked()])->render();
        $this->assertStringContainsString('14M1', $chopHtml);
        $this->assertStringContainsString($first['packing_group'], $chopHtml);
        $this->assertCount(0, $handoff->sources());
        $this->assertCount(0, $capture->ready());
        if (getenv('MRP_CAPTURE_HTML') || getenv('MRP_STUFFING_HTML')) {
            $this->actingAs(new \App\Models\User(['id' => 7, 'username' => 'station-test']));
            if (getenv('MRP_CAPTURE_HTML')) {
                $html = view('sausage.idt', ['title' => 'Issue IDT', 'filter' => '', 'packingContext' => null, 'stuffingQueue' => collect(),
                    'packingLinked' => collect([$context]), 'packingWorkdate' => '2026-12-14', 'queueStats' => collect(['in_progress' => 2]), 'batchStatus' => 'ready_for_packing',
                    'transfer_lines' => collect(), 'items' => DB::table('items')->get(), 'helpers' => new Helpers(), 'errors' => new \Illuminate\Support\ViewErrorBag()])->render();
                file_put_contents(getenv('MRP_CAPTURE_HTML'), $html);
            }
            if (getenv('MRP_STUFFING_HTML')) {
                $html = view('sausage.stuffing', ['title' => 'Stuffing IDTs', 'workdate' => '2026-12-14', 'choppingSources' => collect(),
                    'linkedChopping' => $handoff->linked(), 'receiptContext' => null, 'items' => collect([(object) ['item_code' => 'GMASS', 'description' => 'Mass']]),
                    'configs' => (object) ['tareweight' => 40, 'comport' => 'COM1', 'ip_address' => '127.0.0.1'], 'stuffing_transfers' => collect(),
                    'recipe_outputs' => [], 'generated_orders' => collect(), 'generated_packed_items' => collect(), 'generated_processes' => collect(),
                    'helpers' => new Helpers(), 'errors' => new \Illuminate\Support\ViewErrorBag()])->render();
                file_put_contents(getenv('MRP_STUFFING_HTML'), $html);
            }
        }
    }
}
