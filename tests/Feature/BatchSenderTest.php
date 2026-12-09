<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BcPlans\BcStaging;
use App\Services\BcPlans\ExecutionPublisher;
use App\Services\Stuffing\BatchSender;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BatchSenderTest extends TestCase
{
    use DatabaseTransactions;

    private $staged = [];

    private function staging(): BcStaging
    {
        $test = $this;
        return new class($test) extends BcStaging {
            private $test;

            public function __construct($test)
            {
                $this->test = $test;
            }

            public function stageExecutionOrder(array $header, array $lines): array
            {
                $this->test->record($header, $lines);
                return ['result' => 'staged', 'message' => ''];
            }

            public function statuses(array $transactionIds): array
            {
                return array_fill_keys($transactionIds, ['status' => 'completed', 'message' => '', 'finished_order_no' => 'FPO-ZZ1']);
            }
        };
    }

    public function record(array $header, array $lines): void
    {
        $this->staged[] = [$header, $lines];
    }

    /** One stuffing weighing: step 1 stuffing (mass in, stuffed out), step 2 packing (stuffed in, packed out). */
    private function weighing(int $transfer, string $batch, string $product, float $kg, string $plan = 'ZZPLAN1'): void
    {
        $date = today()->toDateString();
        $row = fn($order, $step, $line, $type, $item, $qty, $process) => ['production_order_no' => $order, 'line_no' => $line, 'item_no' => $item,
            'quantity' => $qty, 'uom' => 'KG', 'location_code' => '2055', 'routing' => $step === 1 ? 'R20' : 'R30', 'process' => $process,
            'recipe' => "ZZR{$step}", 'external_document_no' => 'ZZR', 'step' => $step, 'line_type' => $type, 'idt_transfer_id' => $transfer,
            'weighed_item' => 'GZM', 'packed_item' => $product, 'batch_no' => $batch, 'net_weight' => $kg, 'plan_order_no' => $plan,
            'transaction_id' => "GPO:{$order}", 'transaction_date' => $date, 'published' => 0, 'created_at' => now(), 'updated_at' => now()];
        // One by one: SQL Server types a multi-row insert's column from its first row.
        foreach ([
            $row("P20_3_{$transfer}", 1, 1000, 'output', 'GZS', $kg * 0.98, 'Stuffing'),
            $row("P20_3_{$transfer}", 1, 2000, 'consumption', 'GZM', $kg, 'Stuffing'),
            $row("P20_3_{$transfer}", 1, 3000, 'consumption', 'HZC', 2, 'Stuffing'),
            $row("P30_3_{$transfer}", 2, 1000, 'output', $product, $kg * 0.95, 'Packing'),
            $row("P30_3_{$transfer}", 2, 2000, 'consumption', 'GZS', $kg * 0.98, 'Packing'),
        ] as $r) {
            DB::table('generated_production_orders')->insert($r);
        }
    }

    public function test_batch_ids_are_unique_per_product_and_year()
    {
        $this->assertSame('26-30L14-J1', BatchSender::batchId('30L14', 'J1', '2026-11-30'));
        $this->assertNotSame(BatchSender::batchId('30L14', 'J1', '2026-11-30'), BatchSender::batchId('30L14', 'J2', '2026-11-30'));
        $this->assertNotSame(BatchSender::batchId('30L14', 'J1', '2026-11-30'), BatchSender::batchId('30L14', 'J1', '2027-11-30'));
        $this->assertSame('26-31M3-J1', BatchSender::batchId('31m3', 'J1', '2027-01-01'));   // December batch weighed in January
        $this->assertSame('261202-X7-J1', BatchSender::batchId('X7', 'J1', '2026-12-02'));
    }

    public function test_weighings_of_a_batch_add_up_to_one_order_per_step_and_are_sent_once()
    {
        $this->weighing(990001, '99Z1', 'JZA', 100);
        $this->weighing(990002, '99Z1', 'JZA', 50);
        $this->weighing(990003, '99Z1', 'JZB', 80);   // same floor batch, another product: another batch ID
        $today = today()->toDateString();
        $sender = new BatchSender($this->staging());
        $batches = $sender->batches($today, $today, '99Z1')->keyBy('packed_item');
        $uid = BatchSender::batchId('99Z1', 'JZA', $today);
        $this->assertSame($uid, $batches['JZA']->uid);
        $this->assertSame(2, $batches['JZA']->weighings);
        $this->assertEquals(150, $batches['JZA']->stuffed_kg);
        [$stuffing, $packing] = $batches['JZA']->orders;
        $this->assertEquals(147, $stuffing['quantity']);
        $this->assertEquals([[1000, 'output', 'GZS', 147], [2000, 'consumption', 'GZM', 150], [3000, 'consumption', 'HZC', 4]],
            array_map(fn($l) => [$l['line_no'], $l['line_type'], $l['item_no'], $l['quantity']], $stuffing['lines']));
        $this->assertEquals(142.5, $packing['quantity']);

        $s = $sender->send([$uid], $today, $today, 'tester', null);
        $this->assertSame([1, 2, 2], [$s['batches'], $s['orders'], $s['staged']]);
        $this->assertMatchesRegularExpression('/^SB\d{6}-\d+$/', $s['send_id']);
        [$header, $lines] = $this->staged[0];
        $this->assertStringStartsWith('P20_3_A', $header['production_order_no']);
        $this->assertSame("AGG:{$s['send_id']}:{$header['production_order_no']}", $header['transaction_id']);
        $this->assertSame('ZZPLAN1', $header['plan_order_no']);
        $this->assertSame([$uid], array_values(array_unique(array_column($lines, 'batch_no'))));

        $marked = DB::table('generated_production_orders')->whereIn('idt_transfer_id', [990001, 990002])->get();
        $this->assertTrue($marked->every(fn($l) => $l->send_id === $s['send_id'] && $l->batch_uid === $uid && $l->released_to === 'aggregate'));
        $this->assertSame(0, (new ExecutionPublisher($this->staging()))->run(500, true, $marked->pluck('production_order_no')->unique()->all())['candidates']);
        $this->assertNull($sender->send([$uid], $today, $today, 'tester', null)['send_id']);   // nothing left to send
        $this->assertTrue($sender->batches($today, $today, '99Z1')->pluck('packed_item')->contains('JZB'));

        $this->assertGreaterThanOrEqual(2, $sender->refreshStatuses());   // and any real sends still waiting in this database
        $this->assertSame(['completed'], DB::table('aggregated_production_orders')->where('send_id', $s['send_id'])->pluck('bc_status')->unique()->all());
    }

    public function test_held_orders_wait_for_the_send_and_the_page_works()
    {
        config(['production_orders.aggregate' => true]);
        $this->weighing(990011, '99Z2', 'JZA', 60);
        $this->assertSame(0, (new ExecutionPublisher($this->staging()))->run(500, true, ['P20_3_990011'])['candidates']);

        $this->app->instance(BatchSender::class, new BatchSender($this->staging()));
        $user = User::firstOrCreate(['username' => 'zz_test_send'], ['email' => 'zz_test_send@example.invalid']);
        $this->actingAs($user)->get(route('stuffing_send', ['q' => '99Z2']))->assertOk()->assertSee(BatchSender::batchId('99Z2', 'JZA', today()->toDateString()));
        $this->post(route('stuffing_send_post'), ['batches' => [BatchSender::batchId('99Z2', 'JZA', today()->toDateString())]])->assertRedirect();
        $this->assertSame(2, DB::table('aggregated_production_orders')->where('batch_uid', 'like', '%99Z2%')->count());
        $this->get(route('stuffing_send'))->assertOk()->assertSee('SB');
    }
}
