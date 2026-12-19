<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BcPlans\ExecutionPublisher;
use App\Services\BcPlans\PlanSource;
use App\Services\Combined\ChoppingPlan;
use App\Services\Combined\CombinedOrderException;
use App\Services\Combined\CombinedOrders;
use App\Services\Combined\CombinedWorkbook;
use App\Services\Combined\Demand;
use App\Services\Combined\RecipeBook;
use App\Services\Combined\RecipeCombiner;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * One order from stuffing to packing. Recipes used, per 100 kg of filling GZF:
 *   chopping  ZZC  50 meat GZK (minced) + 48 other + 2 dry HZD  -> 100 mass GZM
 *   stuffing  ZZS  80 mass + 160 casing HZC                      -> 80 GZF   (a repeated casing line has quantity 0)
 *   packing   ZZP  100 GZF + 2 film HZL -> 99 JZA local (ZZPE: 3 film, export); ZZQ makes JZB from the same filling,
 *             ZZR makes JZD from another filling GZG of the same mass
 */
class CombinedOrdersTest extends TestCase
{
    use DatabaseTransactions;

    private $user;
    private $orders;
    public $sent = [];
    public $closed = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(today()->setTime(10, 0));
        config(['combined.enabled' => true, 'combined.close_plan_when_done' => true]);
        $this->user = User::firstOrCreate(['username' => 'zz_test_combined'], ['email' => 'zz_test_combined@example.invalid', 'role' => 'user']);

        // Only this test's plans are planned; everything is rolled back afterwards.
        DB::table('bc_plan_orders')->whereIn('status', ['open', 'released', 'firm_planned'])->update(['status' => 'withdrawn']);
        DB::table('bc_plan_orders')->where('plan_date', today()->toDateString())->update(['status' => 'withdrawn']);
        foreach (['combined_order_weighings', 'combined_order_batches', 'combined_orders', 'chopping_plan_runs'] as $t) {
            DB::table($t)->delete();
        }
        DB::table('combined_settings')->update(['value' => '1']);
        (new RecipeCombiner())->store((new RecipeCombiner())->build($this->recipes(), 'test'));

        DB::table('items')->whereIn('code', ['JZA', 'JZB', 'JZD'])->delete();
        $test = $this;
        $this->app->instance(ExecutionPublisher::class, new class($test) extends ExecutionPublisher {
            private $t;
            public function __construct($t) { $this->t = $t; }
            public function publishNow(array $orderNos): array
            {
                $this->t->sent = array_merge($this->t->sent, $orderNos);
                DB::table('generated_production_orders')->whereIn('production_order_no', $orderNos)->update(['bc_staged_at' => now(), 'bc_status' => 'pending']);
                return ['candidates' => count($orderNos), 'staged' => count($orderNos), 'duplicate' => 0, 'rejected' => 0, 'errors' => 0, 'statuses' => 0];
            }
        });
        $this->app->instance(PlanSource::class, new class($test) implements PlanSource {
            private $t;
            public function __construct($t) { $this->t = $t; }
            public function name(): string { return 'test'; }
            public function fetch(string $from, string $to): array { return []; }
            public function close(string $planNo, ?string $user = null): void { $this->t->closed[] = $planNo; }
        });
        $this->orders = app(CombinedOrders::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function recipes(): array
    {
        $id = 0;
        $r = function ($process, $recipe, $out, $batch, $oloc, $in, $qty, $iloc, $uom = 'KG') use (&$id) {
            return (object) ['id' => ++$id, 'process' => $process, 'recipe' => $recipe, 'output_item' => $out, 'output_item_dec' => null,
                'output_item_uom' => 'KG', 'batch_size' => $batch, 'output_item_location' => $oloc, 'input_item' => $in, 'input_item_desc' => "Test {$in}",
                'input_item_uom' => $uom, 'input_item_qt_per' => $qty, 'input_item_location' => $iloc];
        };
        return [
            $r('Stuffing', 'ZZS', 'GZF', 80, '2055', 'GZM', 80, '2055'),
            $r('Stuffing', 'ZZS', 'GZF', 80, '2055', 'HZC', 0, '2035', 'MTR'),
            $r('Stuffing', 'ZZS', 'GZF', 80, '3535', 'HZC', 160, '2035', 'MTR'),   // wrong output location on one line, as 1230N97
            $r('Stuffing', 'ZZT', 'GZG', 80, '2055', 'GZM', 80, '2055'),
            $r('Packing', 'ZZP', 'JZA', 99, '3535', 'GZF', 100, '2055'),
            $r('Packing', 'ZZP', 'JZA', 99, '3535', 'HZL', 2, '2035'),
            $r('Packing', 'ZZPE', 'JZA', 99, '3600', 'GZF', 100, '2055'),
            $r('Packing', 'ZZPE', 'JZA', 99, '3600', 'HZL', 3, '2035'),
            $r('PACKING', 'ZZQ', 'JZB', 99, '3535', 'GZF', 100, '2055'),
            $r('Packing', 'ZZR', 'JZD', 99, '3535', 'GZG', 100, '2055'),
            $r('chopping ', 'ZZC', 'GZM', 80, '2055', 'GZK', 40, '2055'),
            $r('Chopping', 'ZZC', 'GZM', 80, '2055', 'HZD', 1.6, '2005'),
            $r('Chopping', 'ZZC', 'GZM', 80, '2055', 'G8901', 20, '2055'),
            $r('Mincing', 'ZZM', 'GZK', 100, '2055', 'G1ZA', 99.5, '1570'),          // either cut makes it
            $r('Mincing', 'ZZM', 'GZK', 100, '2055', 'G1ZB', 99.5, '1570'),
        ];
    }

    private function planOrder(string $no, string $item, int $batches, float $kg = 80, ?string $date = null): void
    {
        $now = now();
        $date = $date ?? today()->toDateString();
        DB::table('bc_plan_orders')->insert(['plan_no' => $no, 'item_no' => $item, 'description' => "Test {$item}", 'location_code' => '3535',
            'plan_date' => $date, 'uom' => 'KG', 'batch_uom' => 'BATCH', 'batch_size_base' => $kg, 'planned_qty' => $kg * $batches,
            'executed_qty' => 0, 'remaining_qty' => $kg * $batches, 'status' => 'open', 'section' => 'Sausage', 'sections' => 'Sausage',
            'created_at' => $now, 'updated_at' => $now]);
        for ($i = 1; $i <= $batches; $i++) {
            DB::table('bc_plan_batches')->insert(['batch_code' => "{$no}-{$i}", 'plan_no' => $no, 'plan_line_no' => 10000, 'batch_no' => $i,
                'item_no' => $item, 'location_code' => '3535', 'due_date' => $date, 'batch_uom' => 'BATCH', 'quantity' => 1,
                'base_uom' => 'KG', 'quantity_base' => $kg, 'bc_status' => 'sent', 'wms_status' => 'pending', 'source' => 'bc',
                'created_at' => $now, 'updated_at' => $now]);
        }
    }

    private function list()
    {
        return DB::table('combined_orders')->orderBy('batch_seq')->get();
    }

    private function input(int $id, float $kg = 80): object
    {
        return $this->orders->recordInput($id, $kg, today(), 'DAY', $this->user->id, true);
    }

    private function outputWeight(int $id, float $kg, bool $last = true, string $location = '3535', bool $confirmed = false): object
    {
        return $this->orders->recordOutput($id, ['total_weight' => $kg, 'location_code' => $location, 'transfer_type' => 0],
            $last, 'NIGHT', $this->user->id, $confirmed);
    }

    private function lines(string $orderNo): array
    {
        return DB::table('generated_production_orders')->where('production_order_no', $orderNo)->orderBy('line_no')
            ->pluck('quantity', 'item_no')->map(fn($q) => (float) $q)->all();
    }

    // ---------------- recipes ----------------

    public function test_recipes_fold_into_one_with_scaled_quantities_and_their_sources()
    {
        $r = DB::table('combined_recipes')->where('packed_item', 'JZA')->where('location_code', '3535')->first();
        $this->assertSame(['CB-ZZP-GZM', 'ok', 'GZM', 'GZF', 'Stuffing ZZS > Packing ZZP'],
            [$r->code, $r->status, $r->mass_item, $r->filled_item, $r->steps]);
        $lines = DB::table('combined_recipe_lines')->where('code', $r->code)->get()->keyBy('input_item');
        $this->assertEqualsCanonicalizing(['GZM', 'HZC', 'HZL'], $lines->keys()->all());   // the filling is gone
        $this->assertEquals([100, 200, 2], [(float) $lines['GZM']->qty_per, (float) $lines['HZC']->qty_per, (float) $lines['HZL']->qty_per]);
        $this->assertSame(['mass', 'input', 'output'], [$lines['GZM']->basis, $lines['HZC']->basis, $lines['HZL']->basis]);
        $sources = DB::table('combined_recipe_sources')->where('code', $r->code)->pluck('used_as')->countBy();
        $this->assertEquals(['folded' => 1, 'duplicate' => 1, 'used' => 3], $sources->all());
    }

    public function test_a_recipe_that_needs_a_decision_is_not_used()
    {
        $rows = $this->recipes();
        $rows[] = (object) (['id' => 900, 'input_item_qt_per' => 170] + (array) $rows[2]);   // casing 160 and 170
        $r = collect((new RecipeCombiner())->build($rows, 'test'))->firstWhere('packed_item', 'JZA');
        $this->assertSame('review', $r['status']);
        $this->assertStringContainsString('different quantities', $r['issues']);
    }

    public function test_workbook_formulas_give_the_combined_quantities()
    {
        $recipes = (new RecipeCombiner())->build($this->recipes(), 'test');
        $path = tempnam(sys_get_temp_dir(), 'cmb') . '.xlsx';
        (new CombinedWorkbook())->save($recipes, $path);
        $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
        unlink($path);
        $this->assertSame(['To', 'From', 'Review'], $book->getSheetNames());
        $row = 2;
        foreach ($recipes as $r) {
            foreach ($r['lines'] as $l) {
                $this->assertSame($l['input_item'], $book->getSheetByName('To')->getCell("I{$row}")->getValue());
                $this->assertEqualsWithDelta($l['qty_per'], $book->getSheetByName('To')->getCell("L{$row}")->getCalculatedValue(), 0.00001);
                $row++;
            }
        }
    }

    // ---------------- planning and batches ----------------

    public function test_released_batches_become_numbered_orders_both_stations_see()
    {
        $this->planOrder('ZZPLAN1', 'JZA', 2);
        DB::table('idt_transfers')->insert(['product_code' => 'GZM', 'batch_no' => CombinedOrders::prefix(today()) . '4', 'total_weight' => 1,
            'location_code' => '', 'user_id' => $this->user->id, 'created_at' => now()]);   // typed on the old screen
        $this->assertSame(2, $this->orders->plan()['created']);
        $prefix = CombinedOrders::prefix(today());
        $this->assertSame([$prefix . '5', $prefix . '6'], $this->list()->pluck('batch_no')->all());
        $again = $this->orders->plan();
        $this->assertSame([0, 0, 2], [$again['created'], $again['removed'], $again['kept']]);
        foreach ([route('combined_stuffing'), route('combined_packing', ['upcoming' => 1]), route('combined_orders')] as $url) {
            $this->actingAs($this->user)->get($url)->assertOk()->assertSee($prefix . '5')->assertSee('JZA');
        }
        $this->assertSame('30L', CombinedOrders::prefix(Carbon::parse('2026-11-30')));
        $this->assertSame('05J', CombinedOrders::prefix(Carbon::parse('2026-09-05')));
    }

    public function test_combining_halves_the_orders_and_leaves_started_ones_and_shifts()
    {
        $this->planOrder('ZZPLAN1', 'JZA', 5);
        $this->orders->plan();
        $first = $this->list()->first();
        $this->input($first->id);
        $this->orders->setShift([$this->list()[1]->id], 'NIGHT');
        $s = $this->orders->combine(2, $this->user->id);
        $this->assertSame([4, 2], [$s['removed'], $s['created']]);
        $this->assertEquals([80, 160, 160], $this->list()->pluck('planned_kg')->map(fn($v) => (float) $v)->all());
        $this->assertSame('NIGHT', $this->list()[1]->shift);
        $this->assertSame(5, DB::table('combined_order_batches')->distinct()->count('batch_code'));
        $this->orders->combine(1, $this->user->id);
        $this->assertCount(5, $this->list());
        $this->expectException(CombinedOrderException::class);
        $this->orders->combine(11, $this->user->id);
    }

    public function test_orders_follow_the_bc_plan_until_they_are_stuffed()
    {
        $this->planOrder('ZZPLAN1', 'JZA', 2);
        $this->orders->plan();
        $this->input($this->list()[0]->id);
        DB::table('bc_plan_batches')->where('batch_code', 'ZZPLAN1-2')->update(['wms_status' => 'cancelled']);
        $this->orders->plan();
        $this->assertSame(['stuffed'], $this->list()->pluck('status')->all());
    }

    // ---------------- the flow ----------------

    public function test_input_then_output_close_one_order_and_send_it_to_bc()
    {
        $this->planOrder('ZZPLAN1', 'JZA', 1);
        $this->orders->plan();
        $id = $this->list()[0]->id;
        $o = $this->input($id);
        $this->assertSame(['stuffed', 'DAY'], [$o->status, $o->shift]);
        $this->assertSame('in_progress', DB::table('bc_plan_batches')->where('batch_code', 'ZZPLAN1-1')->value('wms_status'));
        // Preview lines at recipe yield: nothing that counts as produced or could be sent.
        $this->assertEquals(['JZA' => 79.2, 'GZM' => 80, 'HZC' => 160, 'HZL' => 1.6], $this->lines($o->order_no));
        $this->assertFalse(DB::table('generated_production_orders')->where('production_order_no', $o->order_no)
            ->where(fn($q) => $q->whereNotNull('transaction_id')->orWhereNotNull('plan_order_no'))->exists());

        $o = $this->outputWeight($id, 78);
        $this->assertSame('closed', $o->status);
        $this->assertEquals(78.0, (float) $o->output_kg);
        // Measured in and out; casings follow the input, film follows the output.
        $this->assertEquals(['JZA' => 78, 'GZM' => 80, 'HZC' => 160, 'HZL' => round(78 / 99 * 2, 5)], $this->lines($o->order_no));
        $row = DB::table('generated_production_orders')->where('production_order_no', $o->order_no)->first();
        $this->assertSame(['ZZPLAN1', 'ZZPLAN1-1', 'CMB:' . $o->order_no], [$row->plan_order_no, $row->batch_code, $row->transaction_id]);
        $this->assertSame('completed', DB::table('bc_plan_batches')->where('batch_code', 'ZZPLAN1-1')->value('wms_status'));
        $t = DB::table('idt_transfers')->orderByDesc('id')->first();
        $this->assertSame(['JZA', $o->batch_no, '2055', '3535'], [$t->product_code, $t->batch_no, $t->transfer_from, (string) $t->location_code]);

        $this->assertStringContainsString('asked to close ZZPLAN1', $this->orders->send($o, 'tester'));
        $this->assertSame([[$o->order_no], ['ZZPLAN1']], [$this->sent, $this->closed]);
    }

    public function test_the_plan_stays_open_while_another_batch_is_left()
    {
        $this->planOrder('ZZPLAN1', 'JZA', 2);
        $this->orders->plan();
        $id = $this->list()[0]->id;
        $this->input($id);
        $this->orders->send($this->outputWeight($id, 78), 'tester');
        $this->assertSame([], $this->closed);
    }

    public function test_local_and_export_transfers_give_one_bc_posting_each_with_their_own_packaging()
    {
        $this->planOrder('ZZPLAN1', 'JZA', 2);
        $this->orders->combine(2, $this->user->id);
        $id = $this->list()[0]->id;
        $this->input($id, 160);
        $this->assertSame('stuffed', $this->outputWeight($id, 99, false)->status);
        $o = $this->outputWeight($id, 49.5, true, '3600');
        // Two BC batches x two locations: per batch, a local and an export posting, each with half of everything.
        $nos = [$o->order_no, $o->order_no . '-2', $o->order_no . '-3', $o->order_no . '-4'];
        [$local1, $export1, $local2, $export2] = array_map(fn($no) => $this->lines($no), $nos);
        $this->assertEquals([99, 2], [$local1['JZA'] + $local2['JZA'], $local1['HZL'] + $local2['HZL']]);
        $this->assertEquals([49.5, 1.5], [$export1['JZA'] + $export2['JZA'], $export1['HZL'] + $export2['HZL']]);
        $this->assertEqualsWithDelta(160, $local1['GZM'] + $export1['GZM'] + $local2['GZM'] + $export2['GZM'], 0.00001); // the whole input, once
        $heads = DB::table('generated_production_orders')->whereIn('production_order_no', $nos)->where('line_no', 1000)
            ->orderBy('production_order_no')->get();
        $this->assertSame([[1, 'ZZPLAN1-1', 0], [1, 'ZZPLAN1-1', 1], [2, 'ZZPLAN1-2', 0], [2, 'ZZPLAN1-2', 1]],
            $heads->map(fn($h) => [(int) $h->plan_batch_no, $h->batch_code, (int) $h->batch_completed])->all());
        $this->assertSame(2, DB::table('bc_plan_batches')->where('plan_no', 'ZZPLAN1')->where('wms_status', 'completed')->count());
        $this->orders->send($o, 'tester');
        $this->assertSame($nos, $this->sent);
    }

    public function test_a_combined_160_kg_order_goes_back_to_bc_as_its_two_batches()
    {
        $this->planOrder('ZZPLAN1', 'JZA', 2);
        $this->orders->combine(2, $this->user->id);
        $id = $this->list()[0]->id;
        $this->input($id, 161.3);
        $o = $this->outputWeight($id, 157.9);
        $first = $this->lines($o->order_no);
        $second = $this->lines($o->order_no . '-2');
        // Each BC batch gets its share (here half); together exactly what was weighed.
        $this->assertEquals([78.95, 80.65], [$first['JZA'], $first['GZM']]);
        foreach (['JZA' => 157.9, 'GZM' => 161.3, 'HZC' => 322.6] as $item => $total) {
            $this->assertEqualsWithDelta($total, $first[$item] + $second[$item], 0.000001, $item);
        }
        $heads = DB::table('generated_production_orders')->whereIn('production_order_no', [$o->order_no, $o->order_no . '-2'])
            ->where('line_no', 1000)->orderBy('production_order_no')->get();
        $this->assertSame([['ZZPLAN1', 1, 'ZZPLAN1-1', 1], ['ZZPLAN1', 2, 'ZZPLAN1-2', 1]],
            $heads->map(fn($h) => [$h->plan_order_no, (int) $h->plan_batch_no, $h->batch_code, (int) $h->batch_completed])->all());
        $this->assertSame(['CMB:' . $o->order_no, 'CMB:' . $o->order_no . '-2'], $heads->pluck('transaction_id')->all());
        $this->assertEqualsWithDelta(161.3, $heads->sum(fn($h) => (float) $h->net_weight), 0.000001);
        $this->orders->send($o, 'tester');
        $this->assertSame([$o->order_no, $o->order_no . '-2'], $this->sent);
        $this->assertSame(['ZZPLAN1'], $this->closed);
    }

    public function test_packing_needs_a_stuffed_batch_and_more_output_than_input_needs_a_yes()
    {
        $this->planOrder('ZZPLAN1', 'JZA', 1);
        $this->orders->plan();
        $id = $this->list()[0]->id;
        $count = DB::table('idt_transfers')->count();
        try {
            $this->outputWeight($id, 10, true, '3535', true);
            $this->fail('packed before stuffing');
        } catch (CombinedOrderException $e) {
            $this->assertStringContainsString('not been stuffed', $e->getMessage());
        }
        $this->assertSame($count, DB::table('idt_transfers')->count());   // nothing half saved
        $this->input($id);
        try {
            $this->outputWeight($id, 85);
            $this->fail('no confirmation asked');
        } catch (CombinedOrderException $e) {
            $this->assertTrue($e->confirmable);
        }
        $this->assertSame('closed', $this->outputWeight($id, 85, true, '3535', true)->status);
        $this->expectException(CombinedOrderException::class);
        $this->input($id);
    }

    public function test_the_mass_can_become_another_product_and_the_first_plan_is_still_to_be_made()
    {
        $this->planOrder('ZZPLAN1', 'JZA', 1);
        $this->planOrder('ZZPLAN2', 'JZB', 1);
        $this->orders->plan();
        $o = DB::table('combined_orders')->where('item_no', 'JZA')->first();
        $this->input($o->id);
        $changed = $this->orders->convert($o->id, 'JZB', 'short of JZB', $this->user->id);
        $this->assertSame(['JZB', 'JZA', 'ZZPLAN2', 'stuffed', $o->batch_no],
            [$changed->item_no, $changed->planned_item, $changed->plan_no, $changed->status, $changed->batch_no]);
        // JZB's own order was taken over; JZA is pending again on a new order.
        $pending = DB::table('combined_orders')->where('status', 'pending')->get();
        $this->assertSame([['JZA', 'ZZPLAN1']], $pending->map(fn($p) => [$p->item_no, $p->plan_no])->all());
        $this->assertSame('in_progress', DB::table('bc_plan_batches')->where('batch_code', 'ZZPLAN2-1')->value('wms_status'));
        $this->assertArrayHasKey('JZB', $this->lines($o->order_no));
    }

    public function test_another_filling_needs_a_yes_and_a_product_without_a_plan_still_goes_to_bc()
    {
        $this->planOrder('ZZPLAN1', 'JZA', 1);
        $this->orders->plan();
        $id = $this->list()[0]->id;
        $this->input($id);
        try {
            $this->orders->convert($id, 'JZD', null, $this->user->id);
            $this->fail('no confirmation asked');
        } catch (CombinedOrderException $e) {
            $this->assertTrue($e->confirmable);
        }
        $this->assertNull($this->orders->convert($id, 'JZD', null, $this->user->id, true)->plan_no);
        $o = $this->outputWeight($id, 79);
        config(['bc_plan.push_unplanned' => false]);
        $this->assertSame(1, (new ExecutionPublisher())->run(10, true, [$o->order_no])['candidates']);
        $this->expectException(CombinedOrderException::class);
        $this->orders->convert($id, 'JZA', null, $this->user->id);
    }

    public function test_a_batch_made_on_another_day_takes_that_days_number()
    {
        $this->planOrder('ZZPLAN1', 'JZA', 1);
        $this->orders->plan();
        $yesterday = today()->subDay();
        $o = $this->orders->recordInput($this->list()[0]->id, 80, $yesterday, 'NIGHT', $this->user->id, false);
        $this->assertSame(CombinedOrders::prefix($yesterday) . '1', DB::table('combined_orders')->where('id', $o->id)->value('batch_no'));
        $this->assertSame(CombinedOrders::prefix($yesterday) . '1', DB::table('idt_transfers')->orderByDesc('id')->value('batch_no'));
    }

    public function test_night_shift_runs_past_midnight()
    {
        $this->assertSame('DAY', CombinedOrders::currentShift(Carbon::parse('06:00')));
        $this->assertSame('NIGHT', CombinedOrders::currentShift(Carbon::parse('18:00')));
        $this->assertSame('NIGHT', CombinedOrders::currentShift(Carbon::parse('02:30')));
    }

    // ---------------- screens ----------------

    private function item(): void
    {
        $columns = DB::getSchemaBuilder()->getColumnListing('items');
        DB::table('items')->insert(array_intersect_key(['code' => 'JZA', 'barcode' => 'ZZ', 'description' => 'Test JZA', 'blocked' => 0,
            'qty_per_unit_of_measure' => 0.5, 'unit_count_per_crate' => 40, 'unit_of_measure' => 'PC'], array_flip($columns)));
    }

    public function test_both_stations_work_through_the_screens()
    {
        $this->item();
        $this->planOrder('ZZPLAN1', 'JZA', 1);
        $this->orders->plan();
        $id = $this->list()[0]->id;
        DB::table('section_vessels')->where('section', 'Stuffing')->orWhere('section', 'All')->delete();
        $vessel = DB::table('section_vessels')->insertGetId(['section' => 'Stuffing', 'name' => 'Trolley', 'tare_kg' => 30, 'is_default' => 1, 'active' => 1]);
        $this->actingAs($this->user);
        $this->get(route('combined_stuffing', ['order' => $id]))->assertOk()->assertSee('Trolley')->assertSee('JZB');
        $this->post(route('combined_input', $id), ['gross' => 110, 'vessel_id' => $vessel, 'production_date' => today()->toDateString(), 'shift' => 'DAY'])
            ->assertRedirect(route('combined_stuffing', ['order' => $id]));
        $this->assertEquals(80.0, (float) $this->list()[0]->input_kg);   // 110 less the vessel

        $this->get(route('combined_packing', ['order' => $id]))->assertOk()->assertSee('Pieces in incomplete Crate');
        $form = ['chiller_code' => 'C1', 'for_export' => '0', 'total_crates' => 4, 'full_crates' => 3, 'incomplete_pieces' => 36, 'shift' => 'DAY', 'last' => '1'];
        $this->post(route('combined_output', $id), ['incomplete_pieces' => 40] + $form);   // a full crate is not an incomplete one
        $this->assertSame('stuffed', $this->list()[0]->status);
        $this->post(route('combined_output', $id), $form)->assertRedirect(route('combined_packing'));
        $o = $this->list()[0];
        $this->assertSame('closed', $o->status);
        $this->assertEquals(78.0, (float) $o->output_kg);                 // (3 x 40 + 36) x 0.5
        $this->assertSame([$o->order_no], $this->sent);
        $this->get(route('combined_lines', $id))->assertOk()->assertJsonFragment(['item_no' => 'HZC']);
        $this->post(route('combined_shift'), ['orders' => [$id], 'shift' => 'NIGHT']);
        $this->assertSame('NIGHT', $this->list()[0]->shift);
    }

    public function test_the_despatch_idt_screen_closes_the_matching_order()
    {
        $this->planOrder('ZZPLAN1', 'JZA', 1);
        $this->orders->plan();
        $id = $this->list()[0]->id;
        $o = $this->input($id);
        $this->actingAs($this->user);
        $form = ['crates_valid' => 1, 'product' => 'JZA', 'batch' => CombinedOrders::prefix(today()), 'batch_no' => $o->batch_seq, 'for_export' => 0,
            'location_code' => '3535', 'chiller_code' => 'C1', 'total_crates' => 2, 'full_crates' => 2, 'incomplete_pieces' => 0, 'pieces' => 80];
        $this->post(route('save_idt'), ['product' => 'JZB', 'weight' => 5] + $form);       // same batch no., another product
        $this->assertSame('stuffed', $this->list()[0]->status);
        $this->post(route('save_idt'), ['weight' => 40, 'more_transfers' => 1] + $form);
        $this->assertSame('stuffed', $this->list()[0]->status);
        $this->post(route('save_idt'), ['weight' => 38] + $form);
        $this->assertSame('closed', $this->list()[0]->status);
        $this->assertEquals(78.0, (float) $this->list()[0]->output_kg);
        $this->assertSame([$o->order_no], $this->sent);

        // A transfer on a closed order cannot be changed under it.
        $transfer = DB::table('combined_order_weighings')->where('role', 'output')->value('idt_transfer_id');
        $this->post(route('edit_idt_issue'), ['item_id' => $transfer, 'weight_edit' => 1, 'pieces_edit' => 1]);
        $this->assertEquals(40.0, (float) DB::table('idt_transfers')->where('id', $transfer)->value('total_weight'));
    }

    public function test_other_screens_leave_its_batches_and_end_of_day_waits_for_packing()
    {
        $this->planOrder('ZZPLAN1', 'JZA', 1);
        $this->orders->plan();
        $this->actingAs($this->user)->postJson('/planned-orders/ZZPLAN1/batches/ZZPLAN1-1/weighings',
            ['item_no' => 'JZA', 'line_type' => 'output', 'gross_kg' => 10, 'manual' => true])->assertStatus(422)->assertJsonFragment(['ok' => false]);
        $this->input($this->list()[0]->id);
        $r = (new \App\Services\BcPlans\EndOfDay())->close(['ZZPLAN1'], $this->user->id, 'tester')['ZZPLAN1'];
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('not packed yet', $r['message']);
    }

    public function test_each_section_sees_only_its_own_work_on_the_shared_orders()
    {
        $this->planOrder('ZZPLAN1', 'JZA', 2);
        $this->orders->plan();
        [$first, $second] = $this->list()->all();
        $this->input($first->id);
        $this->outputWeight($first->id, 10, false);      // being packed: no longer stuffing's work
        $this->actingAs($this->user);
        $row = fn($o) => '<strong>' . $o->batch_no . '</strong>';
        $this->get(route('combined_stuffing'))->assertSee($row($second), false)->assertDontSee($row($first), false)
            ->assertSee('Mass to stuff kg')->assertDontSee('Packed kg');
        $this->get(route('combined_packing'))->assertSee($row($first), false)->assertDontSee($row($second), false)
            ->assertSee('Packed kg')->assertDontSee('Mass to stuff kg');
        $this->get(route('combined_packing', ['upcoming' => 1]))->assertSee($row($second), false);

        // Another area, then a later day, are left out; the choice is remembered.
        $this->get(route('combined_stuffing', ['area' => 'High Care']))->assertDontSee($row($second), false);
        $this->get(route('combined_stuffing'))->assertDontSee($row($second), false);
        $this->get(route('combined_stuffing', ['area' => 'Sausage']))->assertSee($row($second), false);
        DB::table('combined_orders')->where('id', $second->id)->update(['production_date' => today()->addDay()->toDateString()]);
        DB::table('bc_plan_orders')->where('plan_no', 'ZZPLAN1')->update(['plan_date' => today()->addDay()->toDateString()]);
        $this->get(route('combined_stuffing', ['area' => 'all']))->assertDontSee($row($second), false);
        $this->get(route('combined_stuffing', ['area' => 'all', 'later' => 1]))->assertSee($row($second), false);

        // The order list, one section at a time, with that section's own shift.
        $cell = fn($o) => '<td>' . $o->batch_no . '</td>';
        $this->get(route('combined_orders', ['step' => 'stuffing', 'status' => 'todo']))->assertSee($cell($second), false)->assertDontSee($cell($first), false);
        $this->get(route('combined_orders', ['step' => 'stuffing', 'status' => 'done']))->assertSee($cell($first), false)
            ->assertSee('<td>Day</td>', false)->assertDontSee('Packed kg');
        $this->get(route('combined_orders', ['step' => 'packing']))->assertSee($cell($first), false)->assertDontSee($cell($second), false)
            ->assertSee('<td>Night</td>', false)->assertDontSee('Mass to stuff kg');
    }

    public function test_packing_plans_show_under_stuffing_only_where_nothing_acts_on_the_filter()
    {
        $this->planOrder('ZZPLAN1', 'JZA', 1);
        DB::table('bc_plan_orders')->where('plan_no', 'ZZPLAN1')->update(['process' => 'Packing']);
        $find = fn($combined) => \App\Services\BcPlans\PlanProcess::filter(DB::table('bc_plan_orders AS p')->where('p.plan_no', 'ZZPLAN1'),
            'Sausage:Stuffing', 'p', $combined)->exists();
        $this->assertTrue($find(true));
        $this->assertFalse($find(false));
        $this->assertFalse((new \App\Services\BcPlans\EndOfDay())->candidates(today()->toDateString(), 'Sausage:Stuffing')->contains('plan_no', 'ZZPLAN1'));
        $this->actingAs($this->user)->get('/planned-orders?pp_section=Sausage:Stuffing')->assertOk()->assertSee('ZZPLAN1');
    }

    public function test_a_recipe_held_in_bc_is_not_used()
    {
        config(['combined_held' => ['CB-ZZP-GZM' => 'by-product missing']]);
        $r = collect((new RecipeCombiner())->build($this->recipes(), 'test'))->keyBy('code');
        $this->assertSame('review', $r['CB-ZZP-GZM']['status']);
        $this->assertStringContainsString('by-product missing', $r['CB-ZZP-GZM']['issues']);
        $this->assertSame('ok', $r['CB-ZZPE-GZM']['status']);
    }

    public function test_demand_export_can_be_limited_to_sections()
    {
        \Maatwebsite\Excel\Facades\Excel::fake();
        $this->planOrder('ZZPLAN1', 'JZA', 1);
        DB::table('recipe_data_draft')->insert(array_map(fn($r) => array_map('strval', array_diff_key((array) $r, ['id' => 1, 'output_item_dec' => 1])), $this->recipes()));
        config(['combined.source_table' => 'recipe_data_draft']);
        $date = today()->toDateString();
        $this->actingAs($this->user)->get(route('combined_demand_export', ['date' => $date, 'sections' => 'Stuffing,Packing']))->assertOk();
        \Maatwebsite\Excel\Facades\Excel::assertDownloaded("demand-{$date}.xlsx", fn($e) => collect($e->sheets()[0]->array())
            ->pluck(0)->unique()->sort()->values()->all() === ['Packing', 'Stuffing']);
    }

    public function test_selections_leave_out_what_never_ends_in_a_packed_product()
    {
        $rows = $this->recipes();
        $extra = function ($process, $out, $in) use (&$rows) {
            $rows[] = (object) (['id' => 900 + count($rows), 'process' => $process, 'recipe' => 'ZX' . count($rows), 'output_item' => $out,
                'input_item' => $in] + (array) $rows[0]);
        };
        $extra('Stuffing', 'GXF', 'GXM');       // stuffed, never packed
        $extra('Packing', 'JXB', 'GYM');        // packed only into a blocked product
        $items = \App\Services\Combined\EndProducts::build(new RecipeBook($rows), ['JXB']);
        foreach (['JZA', 'GZF', 'GZM', 'GZK', 'HZC'] as $item) {
            $this->assertArrayHasKey($item, $items);
        }
        foreach (['GXF', 'GXM', 'GYM', 'JXB'] as $item) {
            $this->assertArrayNotHasKey($item, $items);
        }

        \Illuminate\Support\Facades\Cache::put('recipe_end_products:' . config('combined.source_table'), $items, 60);
        $left = \App\Services\Combined\EndProducts::only(collect([(object) ['item_code' => 'GZM'], (object) ['item_code' => 'GXM']]), 'item_code');
        $this->assertSame(['GZM'], $left->pluck('item_code')->all());
        DB::table('template_lines')->whereIn('template_no', ['ZZC', 'ZZX', '1230M32'])->delete();
        $columns = array_flip(DB::getSchemaBuilder()->getColumnListing('template_lines'));
        foreach (['ZZC' => 'GZM', 'ZZX' => 'GXM', '1230M32' => 'G2234'] as $no => $item) {
            DB::table('template_lines')->insert(array_intersect_key(['template_no' => $no, 'item_code' => $item, 'description' => 'Test',
                'type' => 'Output', 'main_product' => 'Yes', 'percentage' => 100, 'units_per_100' => 80, 'unit_measure' => 'KG',
                'location' => '2055', 'shortcode' => 'ZZ'], $columns));
        }
        $offered = \App\Services\Combined\EndProducts::templates(collect(['ZZC', 'ZZX', '1230M32'])->map(fn($n) => (object) ['template_no' => $n]));
        $this->assertSame(['ZZC', '1230M32'], $offered->pluck('template_no')->all());
        $this->actingAs($this->user)->get(route('stuffing_weights'))->assertOk();
    }

    public function test_switched_off_nothing_changes()
    {
        config(['combined.enabled' => false]);
        $this->actingAs($this->user)->get(route('combined_stuffing'))->assertNotFound();
        $this->assertNull($this->orders->forDispatch('30L1', 'JZA'));
        $this->assertFalse(CombinedOrders::covers('GZM', 'JZA') || CombinedOrders::owns(1) || CombinedOrders::ownsBatch('x'));
        $this->get(route('sausage_idt'))->assertOk()->assertDontSee('more_transfers');
    }

    // ---------------- demand and chopping ----------------

    private function demand(): Demand
    {
        return new Demand(new RecipeBook($this->recipes()));
    }

    public function test_demand_per_section_down_to_meat_and_dry_materials()
    {
        $this->planOrder('ZZPLAN1', 'JZA', 1, 198);
        $this->planOrder('ZZPLAN2', 'JZB', 1, 99);
        $this->planOrder('ZZPLAN3', 'GZM', 1, 500);   // a plan for the mass itself is the same demand again
        $rows = collect($this->demand()->plan(today()->toDateString()))->keyBy(fn($r) => $r['section'] . ' ' . $r['item']);
        $qty = fn($key) => $rows[$key]['qty'] ?? null;
        $this->assertEquals([198, 99], [$qty('Packing JZA'), $qty('Packing JZB')]);
        $this->assertEquals([300, 300], [$qty('Stuffing GZM'), $qty('Chopping GZM')]);
        $this->assertEquals(150, $qty('Mincing GZK'));
        $this->assertEquals(149.25, $qty('Butchery GZK'));            // either cut, not both
        $this->assertStringContainsString('any of G1ZA, G1ZB', $rows['Butchery GZK']['description']);
        $this->assertEquals([6, 600, 4], [$qty('Dry materials HZD'), $qty('Dry materials HZC'), $qty('Dry materials HZL')]);
        $this->assertEquals(['JZA' => 200, 'JZB' => 100], $rows['Chopping GZM']['for']);
        $this->assertFalse($rows->contains(fn($r) => $r['item'] === 'G8901'));
    }

    public function test_chopping_runs_are_planned_started_and_closed_against_the_plan()
    {
        DB::table('template_lines')->where('item_code', 'GZM')->delete();
        $columns = array_flip(DB::getSchemaBuilder()->getColumnListing('template_lines'));
        DB::table('template_lines')->insert(array_intersect_key(['template_no' => 'ZZC', 'item_code' => 'GZM', 'description' => 'Mix for test',
            'type' => 'Output', 'main_product' => 'Yes', 'percentage' => 100, 'units_per_100' => 80, 'unit_measure' => 'KG', 'location' => '2055',
            'shortcode' => 'ZZ'], $columns));
        $this->planOrder('ZZPLAN1', 'JZA', 1, 396);   // 400 kg of mass = 160 + 160 + 80
        $today = today()->toDateString();
        $plan = new ChoppingPlan();
        $this->assertSame(3, $plan->generate($today, $this->demand())['created']);
        $runs = fn() => DB::table('chopping_plan_runs')->orderBy('run_seq')->get();
        $this->assertEquals([160, 160, 80], $runs()->pluck('planned_kg')->map(fn($v) => (float) $v)->all());
        $this->assertSame(['ZZC'], $runs()->pluck('template_no')->unique()->all());
        $this->assertEquals([1, 0.5], [ChoppingPlan::batchSize(160, 160), ChoppingPlan::batchSize(80, 160)]);
        $this->assertSame(0, $plan->generate($today, $this->demand())['created']);

        $this->actingAs($this->user)->postJson('/v2/chopping/make/run', ['template_no' => 'ZZC'])->assertOk()->assertJsonPath('success', true);
        $run = $runs()[0];
        $this->assertSame('started', $run->status);
        $this->post('/v2/chopping/save-weighings', ['batch' => $run->chopping_id, 'product' => 'GZK', 'net' => 240]);
        $this->post(route('close_chopping_run'), ['complete_run_number' => $run->chopping_id, 'batch_size' => 1]);
        $this->assertSame('done', $runs()[0]->status);
        $this->assertEquals(240.0, (float) $runs()[0]->actual_kg);

        // It made 80 kg more than planned: one run of 160 is left.
        $plan->generate($today, $this->demand());
        $this->assertEquals([160], $runs()->where('status', 'pending')->pluck('planned_kg')->map(fn($v) => (float) $v)->values()->all());
        $demand = $this->demand();
        $this->assertEquals(240.0, $demand->fulfilment($today, $demand->plan($today))['Chopping']['GZM']);
    }

    public function test_demand_screens_data_and_export()
    {
        // The chopping screen reads both of these scales.
        foreach (['Fresh', 'Continentals'] as $scale) {
            DB::table('scale_configs')->updateOrInsert(['scale' => $scale], ['comport' => 'COM1', 'baudrate' => '9600', 'tareweight' => 0, 'section' => 'chopping', 'user_id' => $this->user->id]);
        }
        $this->planOrder('ZZPLAN1', 'JZA', 1);
        $this->actingAs($this->user)->get(route('combined_demand'))->assertOk()->assertSee('dm_plan_chart');
        $this->get(route('chopping_weigh'))->assertOk()->assertSee('Planned chopping runs')->assertSee('Start Chopping')
            ->assertSee('Stuffing batches waiting for mass');
        $this->get(route('combined_demand_data'))->assertOk()->assertJsonStructure(['date', 'basis', 'sections', 'plan', 'done', 'warnings', 'runs', 'stuffing']);
        $this->get(route('combined_demand_data', ['basis' => 'worked']))->assertOk()->assertJsonPath('basis', 'worked');
        $this->get(route('combined_demand_export'))->assertOk()->assertHeader('content-disposition');
        $this->get(route('combined_demand_export', ['basis' => 'worked']))->assertOk()->assertHeader('content-disposition');
    }

    public function test_a_plan_of_another_day_worked_today_shows_in_the_worked_view_at_what_was_left()
    {
        $today = today()->toDateString();
        $yesterday = today()->subDay()->toDateString();
        $this->planOrder('ZZPLAN1', 'JZA', 2, 80, $yesterday);   // 160 kg due yesterday
        $output = fn($qty, $at) => DB::table('generated_production_orders')->insert(['production_order_no' => 'ZZGPO', 'line_no' => 10000,
            'item_no' => 'JZA', 'quantity' => $qty, 'step' => 1, 'line_type' => 'output', 'plan_order_no' => 'ZZPLAN1', 'created_at' => $at, 'updated_at' => $at]);
        $output(60, today()->subDay()->setTime(15, 0));          // 60 made yesterday: 100 left this morning
        $output(50, today()->setTime(9, 0));                     // worked today
        DB::table('idt_transfers')->insert(['product_code' => 'JZB', 'batch_no' => 'ZZB1', 'total_weight' => 25, 'location_code' => '3535',
            'user_id' => $this->user->id, 'created_at' => now()]);   // packed today without any plan

        $packing = fn($rows) => collect($rows)->where('section', 'Packing')->keyBy('item');
        $this->assertCount(0, $packing($this->demand()->plan($today)));

        $demand = $this->demand();
        $plan = $demand->plan($today, true);
        $this->assertEquals(100, $packing($plan)['JZA']['qty']);
        $this->assertEquals(["JZA (due {$yesterday})" => 100], $packing($plan)['JZA']['for']);
        $rows = $packing(Demand::withUnplanned($plan, $demand->fulfilment($today, $plan, true)));
        $this->assertEquals(0, $rows['JZB']['qty']);              // shown as done without a plan
        $this->assertContains('ZZPLAN1', Demand::workedPlans($today));
    }

    public function test_stuffing_batches_show_as_demand_on_chopping()
    {
        $this->planOrder('ZZPLAN1', 'JZA', 2);
        $this->orders->plan();
        $first = $this->list()[0];
        $this->input($first->id, 80);
        $s = collect(Demand::stuffingBatches(today()->toDateString()))->keyBy('mass');
        $this->assertSame(1, $s['GZM']['waiting']);
        $this->assertEquals(80, $s['GZM']['stuffed_kg']);
        $this->assertEquals(0, $s['GZM']['chopped_kg']);
        $this->assertEquals($s['GZM']['waiting_kg'] + 80, $s['GZM']['short_kg']);
        $this->assertSame([$this->list()[1]->batch_no], $s['GZM']['batches']);
    }
}
