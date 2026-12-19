<?php

namespace Tests\Concerns;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Puts one plausible row in every table, using the same item, location, batch
 * and order everywhere so joins find each other. Use with DatabaseTransactions.
 */
trait SeedsEveryTable
{
    protected User $user;

    /** table => id of the seeded row */
    protected array $ids = [];

    private static ?array $columns = null;

    protected function seedEveryTable(): void
    {
        $this->user = User::firstOrCreate(['username' => 'zz_tester'], ['email' => 'zz_tester@example.invalid']);
        $this->user->forceFill(['role' => 'admin'])->save();

        self::$columns ??= DB::select(
            'SELECT t.name AS tbl, c.name AS col, ty.name AS type, c.max_length AS len, c.is_identity AS ident
             FROM sys.tables t JOIN sys.columns c ON c.object_id = t.object_id JOIN sys.types ty ON ty.user_type_id = c.user_type_id
             WHERE c.is_computed = 0 ORDER BY t.name, c.column_id'
        );
        $rows = [];
        foreach (self::$columns as $c) {
            if (!$c->ident) {
                $rows[$c->tbl][$c->col] = $this->plausible($c);
            }
        }

        // One batch for all tables: a hundred separate inserts made every test half a second slower.
        $sql = 'SET NOCOUNT ON; DECLARE @ids TABLE (tbl nvarchar(200), id bigint);';
        foreach (array_diff(array_keys($rows), ['migrations', 'users', 'scale_configs', 'combined_settings', 'failed_jobs', 'password_resets']) as $table) {
            $row = array_merge($rows[$table], self::FIXED[$table] ?? []);
            $names = implode(', ', array_map(fn ($column) => "[{$column}]", array_keys($row)));
            $values = implode(', ', array_map(fn ($value) => is_int($value) ? $value : "N'" . str_replace("'", "''", $value) . "'", $row));
            $sql .= "\nINSERT INTO [{$table}] ({$names}) VALUES ({$values}); INSERT INTO @ids VALUES (N'{$table}', SCOPE_IDENTITY());";
        }
        foreach (DB::select($sql . "\nSELECT tbl, id FROM @ids WHERE id IS NOT NULL;") as $saved) {
            $this->ids[$saved->tbl] = (int) $saved->id;
        }
        $this->ids['users'] = $this->user->id;

        foreach (self::SCALES as $scale => $section) {
            DB::table('scale_configs')->updateOrInsert(['scale' => $scale], [
                'section' => $section, 'comport' => 'COM3', 'baudrate' => '9600', 'tareweight' => 1.8, 'ip_address' => '127.0.0.1', 'user_id' => $this->user->id,
            ]);
        }
    }

    /** scale name => section, as in the live scale_configs table */
    private const SCALES = [
        'Slaughter' => 'slaughter', 'Offals' => 'offals', 'Beheading' => 'butchery', 'Breaking' => 'butchery', 'Deboning' => 'butchery',
        'Deboning2' => 'butchery', 'Deboning3' => 'butchery', 'Marination' => 'butchery', 'BeefSlicing' => 'beef_lamb', 'BeefReceiving' => 'beef_lamb',
        'Fresh' => 'chopping', 'Continentals' => 'chopping', 'Continental_mass' => 'continental_mass', 'Sausage' => 'sausage', 'stuffing' => 'stuffing',
        'Fresh&bulk recv' => 'despatch', 'Despatch Issue 2' => 'despatch', 'Fresh&bulk issue' => 'fresh_bulk', 'IDT' => 'butchery',
        'Highcare1' => 'highcare1', 'Highcare2' => 'highcare1', 'BaconSlicing' => 'highcare1', 'Highcare_bulk' => 'highcare1',
    ];

    /**
     * Stand-ins for the Business Central tables the app reads, inside this
     * test's transaction: both BC connections share the test connection.
     */
    protected function standInForBusinessCentral(): void
    {
        foreach (['bc240', 'main'] as $name) {
            DB::connection($name)->setPdo(DB::connection()->getPdo())->setReadPdo(DB::connection()->getPdo());
        }
        $ext = '$437dbf0e-84ff-417a-965d-ed2bb9650972';
        $tables = [
            'FCL1$Fixed Asset' . $ext => ['No_' => 'FA1', 'Serial No_' => 'S1', 'Description' => 'Laptop', 'Location Code' => 'ICT', 'Responsible Employee' => 'E1', 'FA Class Code' => 'CE'],
            'FCL1$FA Location' . $ext => ['Code' => 'ICT', 'Name' => 'ICT'],
            'FCL1$Employee' . $ext => ['No_' => 'E1', 'First Name' => 'Test', 'Last Name' => 'Person'],
            'FCL$Vendor' => ['No_' => 'V1', 'Phone No_' => '0700000000'],
            'FCL$Purch_ Inv_ Header' => ['No_' => 'PI1', 'Pay-to Vendor No_' => 'V1', 'Buy-from Vendor No_' => 'V1', 'Buy-from Vendor Name' => 'Farmer', 'Your Reference' => 'ST1',
                'Uncommitted' => 0, 'Vendor Posting Group' => 'PIGFARMERS', 'Buy-from County' => '', 'Posting Date' => now()->format('Ymd')],
            'FCL$Purch_ Inv_ Line' => ['Document No_' => 'PI1', 'Type' => 2, 'Quantity' => 10, 'Amount' => 1000],
            'FCL$Purch_ Cr_ Memo Hdr_' => ['No_' => 'CM1', 'Vendor Cr_ Memo No_' => 'X', 'Your Reference' => 'OTHER'],
            'FCL$Purch_ Cr_ Memo Line' => ['Document No_' => 'CM1', 'Amount' => 1],
        ];
        foreach ($tables as $table => $row) {
            $columns = array_map(fn ($c, $v) => "[$c] " . (is_int($v) ? 'decimal(18,2)' : ($c === 'Posting Date' ? 'datetime' : 'nvarchar(100)')), array_keys($row), $row);
            DB::statement("CREATE TABLE [$table] (" . implode(', ', $columns) . ')');
            $names = implode(', ', array_map(fn ($c) => "[$c]", array_keys($row)));
            DB::insert("INSERT INTO [$table] ($names) VALUES (" . implode(', ', array_fill(0, count($row), '?')) . ')', array_values($row));
        }
    }

    /** Values a page depends on. */
    private const FIXED = [
        'template_header' => ['template_no' => 'T100'],
        'message_push_statuses' => ['status' => 'pending'],
        'choppings' => ['chopping_id' => 'T100-1'],
        'chopping_lines' => ['chopping_id' => 'T100-1'],
        'batches' => ['batch_no' => 'B100', 'from_batch' => '1', 'to_batch' => 2, 'template_no' => 'T100'],
    ];

    private function plausible(object $c)
    {
        $name = strtolower($c->col);

        if (in_array($c->type, ['datetime', 'datetime2', 'smalldatetime'], true)) {
            return now()->format('Ymd H:i:s');
        }
        if ($c->type === 'date') {
            return today()->format('Ymd');
        }
        if ($c->type === 'time') {
            return '08:00:00';
        }
        if (in_array($c->type, ['nvarchar', 'varchar', 'nchar', 'char', 'text', 'ntext'], true)) {
            $value = match (true) {
                (bool) preg_match('/^(item_code|product_code|code|output_item|input_item|itemno|item_no|barcode)$/', $name) => 'G1030',
                str_contains($name, 'location') || $name === 'transfer_from' || $name === 'transfer_to' => '2055',
                str_contains($name, 'uom') || str_contains($name, 'unit_of_measure') => 'KG',
                str_contains($name, 'template_no') => 'T100',
                str_contains($name, 'chopping_id') => 'T100-1',
                str_contains($name, 'batch') => 'B100',
                str_contains($name, 'receipt_no') => 'R100',
                str_contains($name, 'slapmark') || str_contains($name, 'vendor_tag') => 'TAG1',
                $name === 'process_code' => '1',
                $name === 'plan_no' || str_contains($name, 'order') => 'PO100',
                str_contains($name, 'status') => 'open',
                str_contains($name, 'json') || str_contains($name, 'payload') => '[]',
                str_contains($name, 'date') => today()->toDateString(),
                default => 'Test',
            };
            $max = $c->len == -1 ? 4000 : ($c->type[0] === 'n' ? intdiv($c->len, 2) : $c->len);

            return substr($value, 0, $max);
        }
        if (str_ends_with($name, 'user_id') || str_ends_with($name, '_by') || $name === 'edited_by') {
            return $this->user->id;
        }

        return str_contains($name, 'blocked') || str_contains($name, 'deleted') ? 0 : 1;
    }
}
