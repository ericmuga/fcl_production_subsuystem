<?php

namespace Tests\Feature;

use App\Http\Controllers\ApiController;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FakesExternalServices;
use Tests\Concerns\SeedsEveryTable;
use Tests\TestCase;

/**
 * The screens' save buttons: sends a form and checks the row that reached the
 * database. Controllers catch their errors and show a message, so every test
 * also checks that no error message was shown.
 */
class SaveActionsTest extends TestCase
{
    use DatabaseTransactions, FakesExternalServices, SeedsEveryTable;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedEveryTable();
    }

    /* ---------------------------------- Helpers ---------------------------------- */

    private function send(string $uri, array $data = [], string $method = 'POST')
    {
        session()->forget('toastr::messages'); // each save is its own page load
        $files = array_filter($data, fn ($value) => $value instanceof UploadedFile);

        return $this->actingAs($this->user)->from('/users')->call($method, $uri, array_diff_key($data, $files), [], $files);
    }

    private function messages(string $type): array
    {
        $ofType = array_filter(session('toastr::messages', []), fn ($message) => $message['type'] === $type);

        return array_values(array_column($ofType, 'message'));
    }

    /** Compares only the expected columns, of the given row or else the newest one. */
    private function assertSaved(string $table, array $expected, ?int $id = null): void
    {
        $row = DB::table($table)->when($id, fn ($q) => $q->where('id', $id))->orderByDesc('id')->first();
        $actual = array_intersect_key((array) $row, $expected);
        ksort($expected);
        ksort($actual);
        $this->assertEquals($expected, $actual);
    }

    private function csv(array $rows): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('upload.csv', implode("\r\n", $rows) . "\r\n");
    }

    /* ---------------------------------- Add a row ---------------------------------- */

    /** name => [uri, form, table, the new row] */
    public static function additions(): array
    {
        $slaughter = ['receipt_no' => 'R9', 'slapmark' => 'S9', 'carcass_type' => 'G0110', 'vendor_no' => 'V9', 'vendor_name' => 'Farmer',
            'reading' => 82.4, 'net' => 80, 'settlement_weight' => 78, 'meat_percent' => 55, 'classification_code' => 'RM-CLS01'];
        $deboning = ['selected_scale' => 'Deboning', 'product' => '1-G1200', 'product_type' => 'By Product', 'reading' => 22, 'net' => 20,
            'production_process_code' => 4, 'no_of_crates' => 3, 'no_of_pieces' => 5, 'desc' => 'note', 'batch_no' => 'B3'];
        $crates = ['crates_valid' => 1, 'product' => 'J1', 'for_export' => 0, 'location_code' => '3535', 'chiller_code' => 'C1', 'total_crates' => 3,
            'full_crates' => 2, 'incomplete_pieces' => 5, 'pieces' => 45, 'weight' => 22.5, 'desc' => 'x', 'order_no' => 'O1'];
        $fresh = ['product' => 'J1', 'net' => 20.5, 'no_of_pieces' => 4, 'no_of_crates' => 2, 'black_crates' => 1, 'batch_no' => 'B7',
            'order_no' => 'O1', 'desc' => 'cust', 'desc1' => 'local', 'chiller_code' => 'K', 'receiver_id' => 5];
        $freshRow = ['product_code' => 'J1', 'total_weight' => 20.5, 'total_pieces' => 4, 'total_crates' => 2, 'black_crates' => 1, 'batch_no' => 'B7', 'transfer_from' => '1570'];
        $beef = ['product' => '1:BG1:Beef:3:1', 'reading' => 21.8, 'net' => 20, 'no_of_pieces' => 2, 'total_crates' => 1, 'black_crates' => 0, 'prod_date' => '05/01/2026', 'intake_type' => 'BG0'];

        return [
            'slaughter weighing' => ['/slaughter/save-weigh', $slaughter + ['manual_weight' => 'on'], 'slaughter_data',
                ['receipt_no' => 'R9', 'slapmark' => 'S9', 'item_code' => 'G0110', 'actual_weight' => 82.4, 'net_weight' => 80, 'settlement_weight' => 78, 'meat_percent' => 55, 'manual_weight' => 1]],
            'slaughter weighing with disease' => ['/slaughter/save-weigh', $slaughter + ['disease_investigation' => 'on'], 'disease_entries',
                ['receipt_no' => 'R9', 'slapmark' => 'S9', 'item_code' => 'G0110', 'disease_code' => 'FC20']],
            'disease' => ['/slaughter/record-disease', ['receipt_no' => 'R9', 'slapmark' => 'S9', 'item_code' => 'G0110', 'disease_code' => 'D1'], 'disease_entries',
                ['receipt_no' => 'R9', 'disease_code' => 'D1']],
            'missing slapmark' => ['/slaughter/save-missing', ['ms_slap' => 'S8', 'ms_carcass_type' => 'G0110', 'ms_reading' => 50, 'ms_net' => 47.6, 'ms_settlement_weight' => 47, 'ms_meat_pc' => 50, 'ms_classification' => 'C1'],
                'missing_slap_data', ['slapmark' => 'S8', 'actual_weight' => 50, 'net_weight' => 47.6, 'classification_code' => 'C1']],
            'offals' => ['/slaughter/save-offals', ['product_code' => 'G1', 'net_weight' => 12.25], 'idt_transfers',
                ['product_code' => 'G1', 'total_weight' => 12.25, 'receiver_total_weight' => 12.25, 'location_code' => '3035', 'transfer_from' => '1020', 'manual_weight' => 0]],
            'lairage transfer' => ['/idt_lairage/save', ['product_code' => 'G0101', 'count' => 12], 'lairage_transfers', ['product_code' => 'G0101', 'count' => 12]],

            'beheading pig' => ['/butchery/scale-1-save', ['carcass_type' => 'G1030', 'no_of_carcass' => 2, 'reading' => 100, 'net' => 95.2], 'beheading_data',
                ['item_code' => 'G1030', 'no_of_carcass' => 2, 'process_code' => 0, 'net_weight' => 95.2]],
            'beheading sow' => ['/butchery/scale-1-save', ['carcass_type' => 'G1031', 'no_of_carcass' => 1, 'reading' => 100, 'net' => 97.6], 'beheading_data', ['item_code' => 'G1031', 'process_code' => 1]],
            'carcass sale' => ['/butchery/scale-1-save', ['carcass_type' => 'G1033', 'no_of_carcass' => 1, 'reading' => 100, 'net' => 97.6], 'sales', ['item_code' => 'G1033', 'no_of_carcass' => 1, 'net_weight' => 97.6]],
            'breaking pig' => ['/butchery/scale-2-save', ['carcass_type' => 'G1030', 'item_code' => 'G1100', 'no_of_items' => 10, 'reading2' => 107.5, 'net2' => 100, 'product_type' => 1], 'butchery_data',
                ['item_code' => 'G1100', 'carcass_type' => 'G1030', 'process_code' => 2, 'no_of_items' => 10, 'net_weight' => 100]],
            'breaking sow' => ['/butchery/scale-2-save', ['carcass_type' => 'G1031', 'item_code' => 'G1100', 'no_of_items' => 10, 'reading2' => 107.5, 'net2' => 100, 'product_type' => 1], 'butchery_data',
                ['item_code' => 'G1108', 'process_code' => 3]],
            'breaking for sale' => ['/butchery/scale-2-save', ['carcass_type' => 'G1030', 'item_code' => 'G1101', 'no_of_items' => 3, 'reading2' => 37.5, 'net2' => 30, 'for_sale' => 'on'], 'sales',
                ['item_code' => 'G1101', 'no_of_pieces' => 3, 'net_weight' => 30]],
            'sow parts for sale' => ['/butchery/scale-2-save', ['carcass_type' => 'G1031', 'item_code' => 'G1101', 'no_of_items' => 3, 'reading2' => 37.5, 'net2' => 30, 'for_sale' => 'on'], 'sales',
                ['item_code' => 'G1109', 'no_of_pieces' => 3, 'net_weight' => 30]],
            'deboning' => ['/butchery/scale-3-save', $deboning, 'deboned_data',
                ['item_code' => 'G1200', 'product_type' => 2, 'process_code' => 4, 'no_of_crates' => 2, 'no_of_pieces' => 5, 'narration' => 'note', 'batch_no' => 'B3', 'net_weight' => 20]],
            'deboning for transfer' => ['/butchery/scale-3-save', $deboning + ['for_transfer' => 'on', 'transfer_to' => 2], 'transfers', ['item_code' => 'G1200', 'transfer_to' => 2, 'net_weight' => 20, 'no_of_crates' => 2]],
            'marination' => ['/butchery-marination/save', ['product' => 'G1300-1', 'reading' => 22, 'net' => 20.2, 'no_of_crates' => 1, 'marination_date' => '2026-01-05'], 'deboned_data',
                ['item_code' => 'G1300', 'process_code' => 15, 'product_type' => 1, 'net_weight' => 20.2]],
            'product' => ['/butchery/product-add', ['code' => 'g 1999', 'product' => 'New cut', 'product_type' => 1], 'products', ['code' => 'G1999', 'description' => 'New cut', 'unit_of_measure' => 'KG']],
            'weight split' => ['/butchery/weight-split', ['item_name' => 'Test', 'new_item1' => 'G1', 'new_weight1' => 10, 'new_process1' => 2, 'percent1' => 100], 'splitted_weights',
                ['parent_item' => 'G1030', 'new_item' => 'G1', 'net_weight' => 10]],
            'sale return' => ['/butchery/sales-returns', ['return_item_id' => 0, 'return_item_code' => 'G1033', 'return_no_carcass' => 1, 'return_weight' => 50], 'sales',
                ['item_code' => 'G1033', 'returned' => 2, 'no_of_pieces' => -1, 'actual_weight' => -50, 'net_weight' => -47.6]],

            'beef slicing' => ['/Beef/save', $beef, 'beef_slicing', ['item_code' => 'BG1', 'net_weight' => 20, 'process_code' => 3]],
            'beef slicing return' => ['/Beef/save', $beef + ['return_entry' => 'on'], 'beef_slicing', ['item_code' => 'BG1', 'net_weight' => -20]],
            'beef receiving' => ['/Beef/idt-save', ['product' => 'BG1'] + $beef + ['batch_no' => 'B1', 'description' => 'x'], 'idt_transfers',
                ['product_code' => 'BG1', 'location_code' => '1570', 'transfer_from' => 'B3535', 'receiver_total_weight' => 20, 'production_date' => '2026-01-05']],

            'sausage transfer' => ['/save/idt', $crates + ['batch' => '05', 'batch_no' => 'A'], 'idt_transfers',
                ['product_code' => 'J1', 'location_code' => '3535', 'transfer_from' => '2055', 'total_pieces' => 45, 'total_weight' => 22.5, 'batch_no' => '05A']],
            'sausage transfer for export' => ['/save/idt', ['for_export' => 1] + $crates + ['batch' => '05', 'batch_no' => 'A'], 'idt_transfers', ['location_code' => '3600', 'transfer_type' => 1]],
            'stuffing weight' => ['/sausage/chopping-receipts/save', ['product_code' => 'G22', 'net_weight' => 150, 'batch_no' => '05A', 'output_item' => 'J1'], 'idt_transfers',
                ['product_code' => 'G22', 'total_weight' => 150, 'output_item' => 'J1', 'location_code' => '', 'manual_weight' => 0]],

            'despatch issue by crate' => ['/despatch/issue-idt/save', ['unit_measure' => 'PC', 'product_code' => 'J1', 'location_code' => '4400', 'tranfer_type' => '3535', 'unit_crate_count' => 10, 'calculated_pieces' => 20, 'calculated_weight' => 10, 'chiller_code' => 'C1', 'batch_no' => 'B1'],
                'idt_transfers', ['product_code' => 'J1', 'total_pieces' => 20, 'total_weight' => 10, 'transfer_from' => '3535', 'requires_approval' => 1]],
            'despatch issue by weight' => ['/despatch/issue-idt/save', ['unit_measure' => 'KG', 'product_code' => 'G1', 'location_code' => '4300', 'tranfer_type' => '3535', 'unit_crate_count' => 0, 'no_of_pieces' => 2, 'net' => 10, 'total_crates_kg' => 1, 'black_crates_kg' => 0, 'batch_no' => 'B1', 'receiver_id' => 5],
                'idt_transfers', ['total_weight' => 10, 'receiver_total_weight' => 10, 'received_by' => 5, 'requires_approval' => 0]],
            'despatch stocks' => ['/despatch/stocks-save', ['product' => 'J1-Sausages', 'reading' => 12.5, 'pieces' => 25, 'chiller_code' => 'C1', 'prod_date' => '05/01/2026'], 'stocks',
                ['product_code' => 'J1', 'weight' => 12.5, 'pieces' => 25, 'location_code' => '3535']],

            'transfer issue' => ['/idt/save-issue', ['product_code' => 'J1', 'location_code' => '3535', 'transfer_from' => '2595', 'net' => 20.5, 'no_of_pieces' => 4, 'total_crates' => 2, 'batch_no' => 'B7', 'manual_weight_available' => 1, 'manual_weight' => 'on'],
                'idt_transfers', ['product_code' => 'J1', 'location_code' => '3535', 'transfer_from' => '2595', 'total_weight' => 20.5, 'manual_weight' => 1]],
            'fresh cuts to despatch' => ['/freshcuts_bulk/idt/create', $fresh + ['transfer_type' => 0], 'idt_transfers', $freshRow + ['location_code' => '3535', 'description' => 'local']],
            'fresh cuts to export' => ['/freshcuts_bulk/idt/create', $fresh + ['transfer_type' => 2], 'idt_transfers', $freshRow + ['location_code' => '3600', 'description' => 'cust']],
            'fresh cuts to sausage' => ['/freshcuts_bulk/idt/create', $fresh + ['transfer_type' => 1, 'transfer_to' => '2055'], 'idt_transfers', $freshRow + ['location_code' => '2055', 'received_by' => 5, 'receiver_total_weight' => 20.5]],
            'fresh cuts to curing' => ['/freshcuts_bulk/idt/create', $fresh + ['transfer_type' => 1, 'transfer_to' => '2500'], 'idt_transfers', $freshRow + ['location_code' => '2500', 'received_by' => 5]],
            'fresh cuts to kitchen' => ['/freshcuts_bulk/idt/create', $fresh + ['transfer_type' => 1, 'transfer_to' => '4400'], 'idt_transfers', $freshRow + ['location_code' => '4400', 'received_by' => 5]],
            'fresh cuts to incinerator' => ['/freshcuts_bulk/idt/create', $fresh + ['transfer_type' => 1, 'transfer_to' => '4300'], 'idt_transfers', $freshRow + ['location_code' => '4300', 'requires_approval' => 1]],
            'highcare bulk' => ['/highcare1/idt-bulk/save', ['product' => 'J31022101', 'transfer_to' => '3535', 'transfer_type' => 2, 'desc_all' => 'x'] + $fresh, 'idt_transfers',
                ['transfer_from' => '2595', 'location_code' => '3600', 'filter1' => 'bulk', 'total_weight' => 20.5]],
            'highcare transfer' => ['/highcare1/save/high-care-idt', $crates + ['net_weight' => 23, 'transfer_from' => '2595', 'batch_no' => 'B7'], 'idt_transfers', ['total_weight' => 22.5, 'total_weight2' => 23, 'transfer_from' => '2595']],
            'bacon slicing' => ['/highcare1/save', ['product' => '1:J9:Bacon:3:1:x:Slicing', 'reading' => 22, 'net' => 20, 'no_of_pieces' => 4, 'total_crates' => 1], 'bacon_slicing',
                ['item_code' => 'J9', 'process_code' => 3, 'product_type' => 1, 'net_weight' => 20]],

            'chopping weight' => ['/v2/chopping/save-weighings', ['batch' => 'T100-1', 'product' => 'G5', 'net' => 45.5, 'reading' => 50], 'chopping_lines', ['chopping_id' => 'T100-1', 'item_code' => 'G5', 'weight' => 45.5, 'output' => 0]],
            'spices physical stock' => ['/spices/physical-stock/create', ['item_code' => 'H1', 'quantity' => 12], 'physical_stocks', ['item_code' => 'H1', 'quantity' => 12, 'status' => 1]],
            'asset movement' => ['/asset/save', ['fa' => 'FA1', 'fa_description' => 'Laptop', 'serial_no' => 'S1', 'to_dept' => 'ICT', 'to_user' => 'E1', 'from_dept' => 'HR', 'from_user' => 'E2', 'narration' => 'x', 'auth_username' => 'jdoe'],
                'asset_movements', ['fa' => 'FA1', 'description' => 'Laptop', 'to_dept' => 'ICT', 'authenticated_username' => 'jdoe']],
            'beef item' => ['/data/beef_items/create', ['code' => 'BG77', 'barcode' => '77', 'description' => 'Beef', 'unit_of_measure' => 'KG'], 'beef_lamb_items', ['code' => 'BG77', 'location_code' => '1570']],
            'item with despatch combination' => ['/data/items/create', ['code' => 'J77', 'barcode' => '77', 'description' => 'Saus', 'unit_of_measure' => 'PC', 'qty_per_unit_of_measure' => 0.5, 'unit_count_per_crate' => 20, 'despatch_combo' => 'on'],
                'item_location_combinations', ['item_code' => 'J77', 'location' => '3535']],
        ];
    }

    #[DataProvider('additions')]
    public function testAddsARow(string $uri, array $form, string $table, array $expected)
    {
        $before = DB::table($table)->count();

        $response = $this->send($uri, $form);

        $this->assertSame([], $this->messages('error'));
        $this->assertLessThan(400, $response->getStatusCode(), substr($response->getContent(), 0, 300));
        $this->assertSame($before + 1, DB::table($table)->count());
        if (property_exists(DB::table($table)->orderByDesc('id')->first(), 'user_id')) {
            $expected['user_id'] = $this->user->id;
        }
        $this->assertSaved($table, $expected);
    }

    /* ---------------------------------- Change a row ---------------------------------- */

    /** name => [uri, form with 'ID' for the row's id, table, the changed row] */
    public static function changes(): array
    {
        $receive = ['item_id' => 'ID', 'f_no_of_pieces' => 9, 'net' => 8.5, 'valid_match' => 1, 'chiller_code' => 'C2'];
        $received = ['receiver_total_pieces' => 9, 'receiver_total_weight' => 8.5, 'with_variance' => 1];

        return [
            'lairage accepted' => ['/idt_lairage/receive', ['id' => 'ID', 'qty' => 5, 'reject' => 0], 'lairage_transfers', ['received_qty' => 5, 'receiver_rejected' => 0]],
            'lairage product' => ['/idt_lairage/update', ['transfer_id' => 'ID', 'edit_product_code' => 'G0102'], 'lairage_transfers', ['product_code' => 'G0102']],
            'beheading' => ['/butchery/scale-1-update', ['item_id1' => 'ID', 'edit_carcass' => 'G1031', 'edit_no_carcass' => 1, 'edit_weight1' => 50], 'beheading_data', ['item_code' => 'G1031', 'process_code' => 1, 'net_weight' => 47.6]],
            'breaking' => ['/butchery/scale-2-update', ['item_id' => 'ID', 'edit_product' => 'G1108', 'edit_no_pieces' => 3, 'edit_weight' => 50], 'butchery_data', ['carcass_type' => 'G1031', 'item_code' => 'G1108', 'net_weight' => 42.5]],
            'deboning' => ['/butchery/scale-3-update', ['item_id' => 'ID', 'edit_product' => 'G2', 'edit_production_process' => 4, 'edit_product_type2' => 2, 'edit_weight' => 50, 'edit_crates' => 3, 'edit_crate_weight' => 1.5, 'edit_black_crates' => 1, 'edit_narration' => 'n', 'edit_no_pieces' => 3],
                'deboned_data', ['item_code' => 'G2', 'net_weight' => 45, 'no_of_crates' => 2, 'narration' => 'n', 'edited' => 1]],
            'slicing edit (1.8 kg crates)' => ['/butchery/scale-3-update', ['item_id' => 'ID', 'edit_product' => 'G2', 'edit_production_process' => 4, 'edit_product_type2' => 2, 'edit_weight' => 50, 'edit_crates' => 2, 'edit_no_pieces' => 3],
                'deboned_data', ['item_code' => 'G2', 'net_weight' => 46.4, 'edited' => 1]],
            'marination' => ['/butchery-marination/update', ['item_id' => 'ID', 'edit_product' => 'G2', 'edit_weight' => 50, 'edit_crates' => 1], 'deboned_data', ['item_code' => 'G2', 'net_weight' => 48.2]],
            'sale' => ['/butchery/sales-update', ['item_id' => 'ID', 'edit_carcass' => 'G1034', 'edit_no_carcass' => 2, 'edit_weight' => 50], 'sales', ['item_code' => 'G1034', 'net_weight' => 45.2]],
            'butchery transfer' => ['/butchery/transfers-update', ['item_id' => 'ID', 'edit_carcass' => 'G2', 'edit_weight' => 50, 'edit_crates' => 1], 'transfers', ['item_code' => 'G2', 'net_weight' => 48.2]],
            'butchery scale' => ['/butchery/update/scale-settings', ['item_id' => 'ID', 'edit_comport' => 'COM9', 'edit_ip_address' => '10.0.0.9', 'edit_tareweight' => 2.5], 'scale_configs', ['comport' => 'COM9', 'ip_address' => '10.0.0.9', 'tareweight' => 2.5]],
            'despatch scale keeps its ip' => ['/butchery/update/scale-settings', ['item_id' => 'ID', 'edit_comport' => 'COM9', 'edit_baud' => 4800, 'edit_tareweight' => 2.5], 'scale_configs', ['comport' => 'COM9', 'ip_address' => '127.0.0.1', 'baudrate' => '4800', 'tareweight' => 2.5]],
            'slaughter scale' => ['/scale-settings/update', ['item_id' => 'ID', 'edit_comport' => 'COM9', 'edit_tareweight' => 2.5, 'edit_baud' => 4800], 'scale_configs', ['comport' => 'COM9', 'baudrate' => '4800', 'tareweight' => 2.5]],
            'beef receiving' => ['/Beef/idt-update', ['transfer_id' => 'ID', 'product' => 'BG1', 'from_location' => 'B3535', 'total_crates' => 2, 'no_of_pieces' => 3, 'net' => 18, 'prod_date' => '2026-01-05', 'with_variance' => 1],
                'idt_transfers', ['receiver_total_crates' => 2, 'receiver_total_pieces' => 3, 'receiver_total_weight' => 18, 'with_variance' => 1]],
            'sausage receive' => ['/sausage/receive/idt', $receive, 'idt_transfers', $received],
            'highcare receive' => ['/highcare1/idt/receive-update', $receive, 'idt_transfers', $received],
            'fresh cuts receive' => ['/receive/idt-freshcuts', $receive, 'idt_transfers', $received + ['chiller_code' => 'C2']],
            'despatch receive' => ['/receive/idt', ['crates_valid' => 1, 'item_id' => 'ID', 'chiller_code' => 'C2', 'total_crates' => 2, 'full_crates' => 1, 'incomplete_pieces' => 3, 'pieces' => 13, 'weight' => 6.5, 'valid_match' => 0],
                'idt_transfers', ['receiver_total_pieces' => 13, 'receiver_total_weight' => 6.5, 'receiver_full_crates' => 1]],
            'transfer receive' => ['/idt/save-receive', ['transfer_id' => 'ID', 'receiver_total_pieces' => 9, 'net' => 8.5, 'valid_match' => 1], 'idt_transfers', $received],
            'transfer approval' => ['/idt/approve', ['id' => 'ID', 'approve' => 1, 'narration' => 'ok'], 'idt_transfers', ['approved' => 1, 'description' => 'Test Approval Narration: ok']],
            'sausage transfer edit' => ['/edit/idt-issue', ['item_id' => 'ID', 'for_export_edit' => 1, 'desc_edit' => 'x', 'batch_no_edit' => '05B', 'pieces_edit' => 7, 'weight_edit' => 3.5, 'old_pieces' => 1, 'old_weight' => 1],
                'idt_transfers', ['location_code' => '3600', 'total_pieces' => 7, 'total_weight' => 3.5, 'batch_no' => '05B', 'description' => 'x', 'edited' => 1]],
            'asset cancel' => ['/asset/cancel', ['item_id' => 'ID'], 'asset_movements', ['status' => 2]],
            'spices batch close' => ['/production/batch/close', ['filter' => 'close', 'batch_no' => 'B100'], 'batches', ['status' => 'closed']],
            'chopping batch close' => ['/chopping/batch/close', ['filter' => 'close', 'batch_no' => 'B100', 'from_batch' => 1, 'to_batch' => 4, 'main_item' => 'G1030'], 'batches', ['status' => 'closed', 'to_batch' => 4]],
            'chopping batch post' => ['/chopping/batch/close', ['filter' => 'post', 'batch_no' => 'B100'], 'batches', ['status' => 'posted']],
            'chopping batch lines' => ['/chopping/batch/update', ['item_name' => 'B100', 'item_code' => ['G1030'], 'qty' => [33], 'main_item' => 'none', 'total_output' => 1], 'production_lines', ['quantity' => 33]],
            'spices batch lines' => ['/production/batch/update', ['item_name' => 'B100', 'item_code' => ['G1030'], 'qty' => [34]], 'production_lines', ['quantity' => 34]],
        ];
    }

    #[DataProvider('changes')]
    public function testChangesARow(string $uri, array $form, string $table, array $expected)
    {
        $id = $this->ids[$table] ?? DB::table($table)->where('scale', 'Deboning')->value('id');
        $form = array_map(fn ($value) => $value === 'ID' ? $id : $value, $form);

        $response = $this->send($uri, $form);

        $this->assertSame([], $this->messages('error'));
        $this->assertLessThan(400, $response->getStatusCode(), substr($response->getContent(), 0, 300));
        $this->assertSaved($table, $expected, $id);
    }

    /* ---------------------------------- Reports ---------------------------------- */

    public static function exports(): array
    {
        $uris = ['export-slaughter-combined-report', 'export-slaughter-lines-report', 'export-slaughter-for-nav', 'export-beheading-combined-report', 'export-beheading-lines-report',
            'export-breaking-combined-report', 'export-breaking-lines-report', 'export-deboned-combined-report', 'export-deboning-lines-report', 'export-sausage-entries',
            'sausage/generated-production-orders/export', 'sausage/stuffing-weights/history/export', 'despatch/idt-export', 'despatch/idt-summary-export', 'freshcuts_bulk/idt-report/export',
            'idt/history/export', 'idt/summary/export', 'idt/beef-combined-export', 'chopping/lines-report/export', 'v2/chopping/lines-export', 'asset/movement-history/export'];

        return array_combine($uris, array_map(fn ($uri) => [$uri], $uris));
    }

    #[DataProvider('exports')]
    public function testDownloadsAReport(string $uri)
    {
        $beef = str_contains($uri, 'beef');
        DB::table('batches')->update(['status' => 'posted']);
        DB::table('idt_transfers')->update(['transfer_from' => $beef ? 'B3535' : '1570', 'location_code' => $beef ? '1570' : '2055']);
        $today = today()->toDateString();

        $response = $this->send('/' . $uri, ['date' => $today, 'from_date' => $today, 'to_date' => $today, 'transfer_from' => '1570', 'transfer_to' => '2055']);

        $response->assertOk();
        $rows = \PhpOffice\PhpSpreadsheet\IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet()->toArray();
        $values = array_filter(array_merge(...$rows), fn ($value) => $value !== null);
        $this->assertNotEmpty($values);
        if (!str_contains($uri, 'nav') && !str_contains($uri, 'stuffing-weights')) { // no heading row; no stuffing item in the test data
            $this->assertGreaterThan(1, count($rows), 'The report has no data line.');
        }
    }

    /* ---------------------------------- File uploads ---------------------------------- */

    public function testReceiptsUpload()
    {
        $line = fn ($enrolment, $qty) => "$enrolment,TAG,RC1,V1,Farmer,2026-01-05,G0101,Baconer,$qty";

        $this->send('/slaughter/import-receipts', ['file' => $this->csv([$line('E1', 10), $line('E2', 20), '']), 'slaughter_date' => '2026-01-05']);
        $this->assertSame([], $this->messages('error'));
        $this->assertEquals([10, 20], DB::table('receipts')->where('receipt_no', 'RC1')->orderBy('enrolment_no')->pluck('received_qty')->all());

        // the same file again changes the lines instead of adding them
        $this->send('/slaughter/import-receipts', ['file' => $this->csv([$line('E1', 11), $line('E2', 20)]), 'slaughter_date' => '2026-01-05']);
        $this->assertEquals([11, 20], DB::table('receipts')->where('receipt_no', 'RC1')->orderBy('enrolment_no')->pluck('received_qty')->all());
    }

    public function testReceiptsUploadNamesTheLinesItCouldNotSave()
    {
        $this->send('/slaughter/import-receipts', ['file' => $this->csv(['E1,TAG,RC1,V1,Farmer,2026-01-05,G0101,Baconer,10', 'E2,TAG,RC1,only four']), 'slaughter_date' => '2026-01-05']);

        $this->assertSame(1, DB::table('receipts')->where('receipt_no', 'RC1')->count());
        $this->assertStringContainsString('1 line(s) could not be saved: 2.', implode($this->messages('error')));
    }

    public function testTemplateUploadReplacesTheTemplates()
    {
        $this->send('/template-list/upload', ['file' => $this->csv(['T1,H1,50,Intake,No,SC,2055,KG,Spice', 'T1,G1,50,Output,Yes,SC,2055,KG,Mix'])]);

        $this->assertSame([], $this->messages('error'));
        $this->assertSame(['T1'], DB::table('template_header')->pluck('template_no')->all());
        $this->assertSame(2, DB::table('template_lines')->count());
    }

    public function testBrokenTemplateUploadKeepsTheOldTemplates()
    {
        $this->send('/template-list/upload', ['file' => $this->csv(['T1,H1,50,Intake,No,SC,2055,KG,Spice', 'T1,short line'])]);

        $this->assertNotSame([], $this->messages('error'));
        $this->assertSame(['T100'], DB::table('template_header')->pluck('template_no')->all());
    }

    private const RECIPE_HEADER = 'Process,Output Item,Recipe,Desc,UOM,Batch Size,Location,Input Item,Desc,UOM,Qty Per,Location,Process Code,No Series,Routing';

    public function testRecipeUploadReplacesTheRecipes()
    {
        $this->send('/recipe/upload', ['excel_file' => $this->csv([self::RECIPE_HEADER, 'Mixing,G1,R1,Mix,KG,100,2055,H1,Spice,KG,2.5,2055,MX,NS,RT'])]);

        $this->assertSame([], $this->messages('error'));
        $this->assertSame(1, DB::table('RecipeData')->count());
        $this->assertSaved('RecipeData', ['output_item' => 'G1', 'input_item' => 'H1', 'input_item_qt_per' => 2.5, 'batch_size' => 100]);
    }

    public function testBrokenRecipeUploadKeepsTheOldRecipesAndSaysSo()
    {
        foreach ([[self::RECIPE_HEADER], [self::RECIPE_HEADER, 'Mixing,G1,R1'], ['some,other,file']] as $rows) {
            $this->send('/recipe/upload', ['excel_file' => $this->csv($rows)]);

            $this->assertNotSame([], $this->messages('error'));
            $this->assertSame([], $this->messages('success'));
            $this->assertSame(1, DB::table('RecipeData')->count());
        }
    }

    public function testStocksUpload()
    {
        $this->send('/import-stocks', ['file' => $this->csv(['product_code,weight,pieces,location_code,chiller_code,stock_date', 'J1,12.5,25,3535,C1,46027'])]);

        $this->assertSame([], $this->messages('error'));
        $this->assertSaved('stocks', ['product_code' => 'J1', 'weight' => 12.5, 'pieces' => 25]);
    }

    /* ---------------------------------- Chopping and spices ---------------------------------- */

    public function testChoppingRunFromStartToClose()
    {
        DB::table('template_lines')->delete();
        $line = ['template_no' => 'T7', 'percentage' => 1, 'main_product' => 'No', 'shortcode' => 'x', 'location' => '2055', 'unit_measure' => 'KG'];
        DB::table('template_lines')->insert($line + ['item_code' => 'H1', 'description' => 'Spice', 'type' => 'Intake', 'units_per_100' => 2]);
        DB::table('template_lines')->insert($line + ['item_code' => 'G99', 'description' => 'Mix', 'type' => 'Output', 'units_per_100' => 100]);

        $run = $this->send('/v2/chopping/make/run', ['template_no' => 'T7'])->assertOk()->json('data');
        $this->assertSame('T7-1', $run);
        $this->send('/v2/chopping/save-weighings', ['batch' => $run, 'product' => 'G5', 'net' => 100])->assertOk();

        $close = ['complete_run_number' => $run, 'batch_size' => 1.5];
        $this->send('/v2/chopping/close-run', $close);
        $this->assertSame([], $this->messages('error'));
        $this->assertEquals(1, DB::table('choppings')->where('chopping_id', $run)->value('status'));
        $lines = fn () => DB::table('chopping_lines')->where('chopping_id', $run)->orderBy('id')->get()
            ->map(fn ($l) => [$l->item_code, (float) $l->weight, (int) $l->output])->all();
        $expected = [['G5', 100.0, 0], ['H1', 6.0, 0], ['G99', 106.0, 1]];
        $this->assertSame($expected, $lines());

        // a second click adds nothing
        $this->send('/v2/chopping/close-run', $close);
        $this->assertSame($expected, $lines());
        $this->assertNotSame([], $this->messages('error'));
    }

    public function testBatchIsCreatedWithTheLinesOfItsTemplate()
    {
        $this->send('/chopping/create/batch', ['temp_no' => 'T100-Test', 'status' => 'open', 'from_batch' => 3]);
        $this->assertSame([], $this->messages('error'));
        $batchNo = DB::table('batches')->orderByDesc('id')->value('batch_no');
        $this->assertStringStartsWith('ch-', $batchNo);
        $this->assertSame(1, DB::table('production_lines')->where('batch_no', $batchNo)->count());

        $this->send('/production/batches/create', ['temp_no' => 'T100-Test', 'batch_no' => 'X1', 'output_qty' => 200, 'status' => 'open']);
        $this->assertSame([], $this->messages('error'));
        $this->assertSaved('production_lines', ['batch_no' => 'sp-X1', 'quantity' => 2]);
    }

    public function testPostingASpicesBatchTakesTheSpicesFromStock()
    {
        $this->send('/production/batch/close', ['filter' => 'post', 'batch_no' => 'B100', 'item_array' => ['H1:12.5']]);

        $this->assertSame([], $this->messages('error'));
        $this->assertSaved('spices_stock', ['item_code' => 'H1', 'quantity' => -12.5, 'entry_type' => 2]);
        $this->get('/spices/stock-lines-info/H1')->assertOk()->assertSee('12.50');
    }

    /* ---------------------------------- Products, users, recipes ---------------------------------- */

    public function testProductProcesses()
    {
        $this->send('/butchery/products/add', ['product' => 'Test-G7', 'product_type' => 1, 'process_code' => ['4', '5']]);
        $this->send('/butchery/products/add', ['product' => 'Test-G7', 'product_type' => 1, 'process_code' => ['5', '6']]);
        $this->assertSame([], $this->messages('error'));

        $processes = $this->send('/products/processes_ajax/edit', ['product_code' => 'G7', 'product_type' => 1])->assertOk()->json();
        $this->assertEquals([5, 6], array_column($processes, 'process_code'));

        $id = DB::table('product_processes')->where('product_code', 'G7')->where('process_code', 5)->value('id');
        $this->send('/butchery/products/delete', ['item_id' => $id, 'del_process_code' => 5]);
        $this->assertSame(1, DB::table('product_processes')->where('product_code', 'G7')->count());
    }

    public function testSavingPermissionsReplacesOnlyThatUsersPermissions()
    {
        $other = DB::table('users')->insertGetId(['username' => 'zz_other', 'email' => 'zz_other@example.invalid']);
        DB::table('user_permissions')->delete();
        foreach ([[$other, 'A'], [$this->user->id, 'A'], [$this->user->id, 'B']] as [$user, $code]) {
            DB::table('user_permissions')->insert(['user_id' => $user, 'permission_code' => $code]);
        }

        $this->send('/user/update', ['user_id' => $this->user->id, 'editname' => 'x', 'permission_code' => ['B', 'C']]);

        $this->assertSame([], $this->messages('error'));
        $of = fn ($id) => array_column($this->send('/user/permissions_axios/edit', ['user_id' => $id])->json(), 'permission_code');
        $this->assertSame(['B', 'C'], $of($this->user->id));
        $this->assertSame(['A'], $of($other));

        $this->send('/user/update', ['user_id' => $this->user->id, 'editname' => 'x']); // nothing ticked
        $this->assertSame([], $of($this->user->id));
    }

    public function testDraftRecipeLine()
    {
        $line = ['process' => 'Mixing', 'output_item' => 'G1', 'output_item_uom' => 'KG', 'batch_size' => 100, 'output_item_location' => '2055',
            'input_item' => 'H1', 'input_item_uom' => 'KG', 'input_item_qt_per' => 2.5, 'input_item_location' => '2055'];
        $this->send('/recipe-draft', $line)->assertRedirect('/recipe-draft');
        $this->assertSaved('recipe_data_draft', $line);
        $id = (int) DB::table('recipe_data_draft')->max('id');

        $this->send("/recipe-draft/{$id}", ['input_item_qt_per' => 3] + $line, 'PUT');
        $this->assertSaved('recipe_data_draft', ['input_item_qt_per' => 3], $id);

        $this->send("/recipe-draft/{$id}", [], 'DELETE');
        $this->assertSame(0, DB::table('recipe_data_draft')->where('id', $id)->count());

        $this->send('/recipe-draft/copy-from-live');
        $this->assertSame([], $this->messages('error'));
        $this->assertSame(DB::table('RecipeData')->count(), DB::table('recipe_data_draft')->count());

        $this->send('/recipe-draft/truncate');
        $this->assertSame(0, DB::table('recipe_data_draft')->count());
        $this->assertSame(1, DB::table('RecipeData')->count());
    }

    public function testCancellingAFreshCutsTransfer()
    {
        $id = $this->ids['idt_transfers'];
        $this->send('/freshcuts_bulk/cancel/idt-issue', ['item_id' => $id, 'weight_edit' => 5]);
        $this->assertSaved('idt_transfers', ['total_weight' => 1], $id); // already received: not cancelled

        DB::table('idt_transfers')->where('id', $id)->update(['received_by' => null]);
        $this->send('/freshcuts_bulk/cancel/idt-issue', ['item_id' => $id, 'weight_edit' => 5]);
        $this->assertSaved('idt_transfers', ['total_weight' => 0, 'total_pieces' => 0], $id);
    }

    public function testRejectedLairageTransferSaysRejected()
    {
        $this->send('/idt_lairage/receive', ['id' => $this->ids['lairage_transfers'], 'qty' => 5, 'reject' => 1])->assertJson(['message' => 'Transfer Rejected']);
        $this->assertSaved('lairage_transfers', ['receiver_rejected' => 1]);
    }

    public function testDraftRecipeUpload()
    {
        $this->send('/recipe-draft/import', ['mode' => 'replace', 'excel_file' => $this->csv([self::RECIPE_HEADER, 'Mixing,G1,R1,Mix,KG,100,2055,H1,Spice,KG,2.5,2055,MX,NS,RT'])]);

        $this->assertSame([], $this->messages('error'));
        $this->assertSame(['H1'], DB::table('recipe_data_draft')->pluck('input_item')->all());
    }

    /* ---------------------------------- Planned and combined orders ---------------------------------- */

    /** Their rules are tested in the service tests; here only that the buttons answer. */
    public function testPlannedAndCombinedOrderButtonsAnswer()
    {
        config(['combined.enabled' => true]);
        $order = $this->ids['combined_orders'];
        DB::table('plan_batch_weighings')->update(['wms_order_no' => null]);

        $this->send('/combined/combine', ['multiple' => 1])->assertRedirect();
        $this->send('/combined/demand/chopping')->assertOk()->assertJsonStructure(['message']);
        $this->send("/combined/{$order}/convert", ['item_no' => 'G1030', 'station' => 'packing'])->assertRedirect();
        $this->send('/planned-orders/purge/forget', ['plans' => ['PO100']])->assertRedirect('/planned-orders/purge');
        $this->send('/planned-orders/weighings/' . $this->ids['plan_batch_weighings'], [], 'DELETE')->assertJson(['ok' => true]);
        $this->assertSame(0, DB::table('plan_batch_weighings')->count());
    }

    public function testButtonsThatNeedBusinessCentralSayWhenItIsDown()
    {
        foreach (['/planned-orders/refresh', '/production-plan/sync', '/data/items/refresh-bc'] as $uri) {
            $this->send($uri)->assertRedirect();
            $this->assertNotSame([], $this->messages('error'), $uri);
        }
        $this->send('/sausage/send-to-bc/refresh')->assertRedirect();
        $this->send('/planned-orders/end-of-day', ['plans' => ['PO100']])->assertRedirect('/planned-orders/end-of-day');
        $this->send('/production-plan/PO100/close')->assertRedirect();
    }

    /* ---------------------------------- Lookups the pages make ---------------------------------- */

    public function testLookups()
    {
        $json = fn ($uri, $data = []) => $this->send($uri, $data)->assertOk()->json();

        $this->assertNotEmpty($json('/fetch-transferToLocations-axios'));
        $this->assertEquals(1, $json('/item/details-axios', ['product_code' => 'G1030'])['unit_count_per_crate']);
        $this->assertStringStartsWith('05', $json('/sausage-get-batchno-axios', ['production_date' => '05']));
        $this->assertArrayHasKey('input', $json('/sausage-stuffing-batch-summary-axios', ['batch_no' => 'B100']));
        $this->assertSame('COM3', $json('/butchery/scale-3/config', ['scale' => 'Deboning'])['data']['comport']);
        $this->send('/butchery/scale-3/config', ['scale' => 'None'])->assertNotFound();
        foreach (['idt', 'idt-bulk', 'idt-receive'] as $page) {
            $this->assertSame('Highcare2', $json("/highcare1/{$page}/scale-selection", ['scale' => 'Highcare2'])['scale']);
        }
        $this->send('/load_split_data', ['dateinput' => today()->toDateString()])->assertRedirect();
        $this->actingAs($this->user)->get('/scale-ajax-2?carcass_type=G0199&slapmark=x&vendor_no=1')->assertOk()->assertJson(['total_weighed' => 0]);

        DB::table('transfer_user_rights')->update(['username' => 'jdoe', 'location_code' => 2055]);
        $this->assertSame(1, $json('/check-user-rights', ['username' => 'jdoe', 'location_code' => 2055]));
        $this->assertSame(0, $json('/check-user-rights', ['username' => 'jdoe', 'location_code' => 3535]));
    }

    /* ---------------------------------- Login and outside services ---------------------------------- */

    public function testLogin()
    {
        $this->useFakeServices();
        foreach (['wrong', 'garbage', ''] as $password) {
            $this->from('/')->post('/', ['username' => 'jdoe', 'password' => $password])->assertRedirect('/');
            $this->assertGuest();
        }
        $this->post('/', ['username' => 'jdoe', 'password' => 'right'])->assertRedirect('/');
        $this->assertAuthenticated();
        $this->assertSame(1, DB::table('users')->where('username', 'jdoe')->count());
        $this->get('/')->assertOk();
        $this->get('/logout')->assertRedirect('/');
        $this->assertGuest();

        config(['app.login_api_url' => 'http://127.0.0.1:1/login']); // service is down
        $this->from('/')->post('/', ['username' => 'jdoe', 'password' => 'right'])->assertRedirect('/');
        $this->assertGuest();
    }

    public function testPasswordChecksInsideTheApp()
    {
        $this->useFakeServices();
        foreach (['/validate-user', '/asset/check-user'] as $uri) {
            $answer = $this->send($uri, ['username' => 'FARMERSCHOICE\\jdoe', 'password' => 'right'])->assertOk()->json();
            $this->assertTrue(json_decode($answer, true)['success'], $uri);
        }
    }

    public function testSettlementSmsAndInvoiceNumberReachBusinessCentral()
    {
        $this->standInForBusinessCentral();
        $this->useFakeServices();

        $sms = $this->send('/send-sms', ['MessageParameters' => [['Number' => '254700000000', 'Text' => 'Hello']]])->assertOk();
        $this->assertStringContainsString('254700000000', $sms->getContent());

        $this->send('/update-sms-sent-status', ['settlement_no' => 'ST1'])->assertJson(['success' => true]);
        $this->send('/slaughter/update-pending-etims', ['item_name' => 'ST1', 'cu_inv_no' => 'CU9']);
        $this->assertSame([], $this->messages('error'));
        $invoice = DB::table('FCL$Purch_ Inv_ Header')->first();
        $this->assertEquals(1, $invoice->Uncommitted);
        $this->assertSame('CU9', $invoice->{'Buy-from County'});
        $this->assertSaved('settlement_purchase_invoices', ['settlement_no' => 'ST1', 'cu_inv_no' => 'CU9']);
    }

    /* ---------------------------------- API for other systems ---------------------------------- */

    private function api(string $uri, array $data, string $token = 'test-token')
    {
        config(['app.valid_bearer_token' => 'test-token']);

        return $this->postJson('/api/v1/' . $uri, $data, ['Authorization' => 'Bearer ' . $token]);
    }

    public function testApiNeedsTheToken()
    {
        $this->postJson('/api/v1/fetch-slaughter-data')->assertUnauthorized();
        $this->api('fetch-slaughter-data', [], 'wrong')->assertUnauthorized();
        config(['app.valid_bearer_token' => '']);
        $this->postJson('/api/v1/fetch-slaughter-data', [], ['Authorization' => 'Bearer '])->assertStatus(503);
    }

    public function testApiGivesTheWeighingsOfADay()
    {
        DB::table('choppings')->update(['status' => 1]);
        $today = ['from_date' => today()->toDateString(), 'to_date' => today()->toDateString()];
        foreach (['slaughter-data', 'beheading-data', 'breaking-data', 'deboning-data', 'missing-slaps', 'chopping-data'] as $name) {
            $this->assertCount(1, $this->api("fetch-{$name}", $today)->assertOk()->json(), $name);
        }
        $this->api('fetch-slaughter-data', [])->assertStatus(422);
    }

    public function testApiGivesAChoppingLineOnceWhenTheRunNumberWasUsedBefore()
    {
        DB::table('choppings')->update(['status' => 1]);
        foreach ([1, 2] as $days) {
            DB::table('choppings')->insert(['chopping_id' => 'T100-1', 'status' => 1, 'user_id' => $this->user->id, 'created_at' => now()->subDays($days)]);
        }
        $today = ['from_date' => today()->toDateString(), 'to_date' => today()->toDateString()];
        $this->assertCount(1, $this->api('fetch-chopping-data', $today)->json());

        DB::table('choppings')->whereDate('created_at', today())->update(['status' => 0]); // today's run is still open
        $this->assertCount(0, $this->api('fetch-chopping-data', $today)->json());
    }

    public function testApiReturnTransferIsSavedOnce()
    {
        $this->assertArrayHasKey('G1030', $this->api('returns/products', ['codes' => ['G1030', 'NONE']])->assertOk()->json('products'));

        $location = (new \ReflectionClassConstant(ApiController::class, 'RETURNS_IDT_LOCATIONS'))->getValue()[0];
        $userId = (int) (new \ReflectionClassConstant(ApiController::class, 'RETURNS_IDT_USER_ID'))->getValue();
        if (!DB::table('users')->where('id', $userId)->exists()) {
            DB::unprepared("SET IDENTITY_INSERT users ON; INSERT INTO users (id, username, email) VALUES ({$userId}, 'zz_returns', 'zz_returns@example.invalid'); SET IDENTITY_INSERT users OFF;");
        }
        $transfer = ['external_ref' => 'X-1', 'product_code' => 'G1030', 'location_code' => $location, 'quantity' => 7.5, 'batch_no' => 'B1'];
        $first = $this->api('returns/issue-idt', $transfer)->assertOk()->json();
        $second = $this->api('returns/issue-idt', $transfer)->assertOk()->json();

        $this->assertSame([false, true], [$first['duplicate'], $second['duplicate']]);
        $this->assertSame(1, DB::table('idt_transfers')->where('external_ref', 'X-1')->count());
        $this->assertSaved('idt_transfers', ['total_weight' => 7.5, 'location_code' => $location]);
    }

    public function testBarcodeScannerService()
    {
        $scan = ['request_data' => ['08:00:01 10.0.0.5 616100', '08:00:02 10.0.0.5 616100', '08:00:01 10.0.0.5 616100']];
        $this->postJson('/api/barcodes-insert', $scan)->assertOk()->assertJson(['success' => true]);

        $this->assertSame(2, DB::table('sausage_entries')->where('barcode', '616100')->count());
        $this->postJson('/api/last-insert')->assertOk()->assertSee('08:00:02 10.0.0.5 616100');
    }

    public function testIncompleteSlaughterReceiptIsRefused()
    {
        $this->postJson('/api/v1/save/slaughter-receipts', [['receipt_no' => 'BC2']])->assertStatus(422);
    }
}
