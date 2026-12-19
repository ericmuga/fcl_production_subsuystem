<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Brings other databases to the structure the live one has (reported on
 * 2026-12-19 with database/scripts/schema-report.sql), where tables and columns
 * were changed by hand. On the live database itself this changes nothing.
 *
 * Tables holding rows are never converted to another type: there, a column is
 * at most allowed to be empty, and a remaining difference is logged.
 *
 * Not created here, because other programs own them and this app does not use
 * them: the wms_* sync tables with their procedures, process_lookup and
 * Item_Location_Lookup.
 */
return new class extends Migration
{
    /** table => column => [type, nullable, default] on the live database. */
    private const LIVE = [
        'asset_movements' => ['description' => ['nvarchar(255)', true, null], 'status' => ['smallint', true, '1']],
        'batches' => ['from_batch' => ['nvarchar(50)', true, null], 'to_batch' => ['decimal(18,0)', true, null]],
        'beef_lamb_items' => ['location_code' => ['nvarchar(50)', true, null]],
        'beef_slicing' => ['transfer_from' => ['nvarchar(50)', true, null]],
        'beheading_data' => ['no_of_carcass' => ['float', false, null], 'return_entry' => ['tinyint', true, '0']],
        'choppings_sync' => ['created_at' => ['datetime', true, 'getdate'], 'updated_at' => ['datetime', true, 'getdate']],
        'deboned_data' => ['batch_no' => ['nvarchar(50)', true, null], 'edited' => ['tinyint', true, '0']],
        'idt_changelogs' => ['previous_pieces' => ['int', true, null], 'previous_weight' => ['decimal(18,2)', true, null]],
        'idt_transfers' => [
            'batch_no' => ['varchar(50)', true, null],
            'black_crates' => ['decimal(18,0)', true, '0'],
            'description' => ['varchar(max)', true, null],
            'edited' => ['tinyint', true, '0'],
            'filter1' => ['nvarchar(20)', true, null],
            'full_crates' => ['float', true, null],
            'incomplete_crate_pieces' => ['float', true, null],
            'order_no' => ['varchar(50)', true, null],
            'output_item' => ['varchar(255)', true, null],
            'received_by' => ['int', true, null],
            'receiver_total_weight2' => ['decimal(18,2)', true, null],
            'total_crates' => ['int', true, null],
            'total_pieces' => ['float', true, null],
            'total_weight' => ['decimal(8,2)', false, null],
            'total_weight2' => ['decimal(18,2)', true, null],
            'transfer_from' => ['varchar(50)', true, null],
            'transfer_type' => ['smallint', true, null],
            'with_variance' => ['tinyint', true, null],
        ],
        'items' => ['barcode' => ['nvarchar(255)', true, null], 'blocked' => ['tinyint', true, '0']],
        'product_processes' => ['product_code' => ['varchar(20)', true, null]],
        'product_types' => ['code' => ['tinyint', false, null]],
        'production_lines' => ['quantity' => ['decimal(8,2)', true, null]],
        'sales' => ['no_of_pieces' => ['nvarchar(50)', true, null]],
        'scale_configs' => ['baudrate' => ['nvarchar(20)', true, '9600'], 'ip_address' => ['nvarchar(50)', true, null]],
        'slaughter_data' => ['is_imported' => ['tinyint', true, null]],
        'template_lines' => ['units_per_100' => ['decimal(8,2)', true, null]],
        'users' => ['barcode_id' => ['nvarchar(50)', true, null]],
    ];

    /** Columns that exist live but were never in a migration. */
    private const MISSING_COLUMNS = [
        'chopping_lines' => ['batch_no' => 'nvarchar(50) NULL'],
        'choppings_sync' => ['batch_id' => 'bigint NOT NULL DEFAULT 0', 'unique_identifier' => 'varchar(50) NULL'],
        'missing_slap_data' => ['Published' => 'int NOT NULL DEFAULT 0'],
        'product_processes' => ['product_id' => 'bigint NULL'],
        'slaughter_data' => ['Published' => 'int NOT NULL DEFAULT 0'],
    ];

    public function up()
    {
        $this->createRecipeData();
        $this->createProductionData();

        foreach (self::MISSING_COLUMNS as $table => $columns) {
            foreach ($columns as $column => $definition) {
                if (Schema::hasTable($table) && !Schema::hasColumn($table, $column)) {
                    DB::statement("ALTER TABLE [{$table}] ADD [{$column}] {$definition}");
                }
            }
        }

        $different = [];
        foreach (self::LIVE as $table => $columns) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            $hasRows = DB::table($table)->exists();
            foreach ($columns as $column => $live) {
                if (!$this->match($table, $column, $live, $hasRows)) {
                    $different[] = "{$table}.{$column}";
                }
            }
        }

        if ($different) {
            Log::warning('Columns left as they are because their tables hold data: ' . implode(', ', $different));
        }
    }

    public function down()
    {
        // Nothing to undo: which databases differed, and how, is not recorded.
    }

    /** @return bool whether the column now has the live type */
    private function match(string $table, string $column, array $live, bool $hasRows): bool
    {
        $now = $this->column($table, $column);
        if (!$now) {
            return false;
        }
        [$type, $nullable, $default] = $live;

        if ($hasRows) {
            if ($nullable && !$now->nullable) {
                DB::statement("ALTER TABLE [{$table}] ALTER COLUMN [{$column}] {$now->type} NULL");
            }

            return $now->type === $type;
        }

        $sameDefault = trim((string) $now->default, "()'") === (string) $default;
        if ($now->type === $type && (bool) $now->nullable === $nullable && $sameDefault) {
            return true;
        }

        if ($now->default_name) {
            DB::statement("ALTER TABLE [{$table}] DROP CONSTRAINT [{$now->default_name}]");
        }
        if ($now->type !== $type || (bool) $now->nullable !== $nullable) {
            DB::statement("ALTER TABLE [{$table}] ALTER COLUMN [{$column}] {$type} " . ($nullable ? 'NULL' : 'NOT NULL'));
        }
        if ($default !== null) {
            $value = $default === 'getdate' ? 'getdate()' : "'{$default}'";
            DB::statement("ALTER TABLE [{$table}] ADD DEFAULT {$value} FOR [{$column}]");
        }

        return true;
    }

    private function column(string $table, string $column): ?object
    {
        $row = DB::selectOne(
            'SELECT ty.name, c.max_length, c.precision, c.scale, c.is_nullable AS nullable, dc.name AS default_name, dc.definition AS [default]
             FROM sys.columns c
             JOIN sys.types ty ON ty.user_type_id = c.user_type_id
             LEFT JOIN sys.default_constraints dc ON dc.object_id = c.default_object_id
             WHERE c.object_id = OBJECT_ID(?) AND c.name = ?',
            [$table, $column]
        );
        if (!$row) {
            return null;
        }

        $length = (int) $row->max_length; // bytes; nvarchar uses two per character, -1 is max
        $row->type = match ($row->name) {
            'nvarchar' => 'nvarchar(' . ($length === -1 ? 'max' : intdiv($length, 2)) . ')',
            'varchar' => 'varchar(' . ($length === -1 ? 'max' : $length) . ')',
            'decimal' => "decimal({$row->precision},{$row->scale})",
            default => $row->name,
        };

        return $row;
    }

    private function createRecipeData(): void
    {
        if (Schema::hasTable('RecipeData')) {
            return;
        }

        DB::statement('CREATE TABLE [RecipeData] (
            [id] int IDENTITY(1,1) NOT NULL PRIMARY KEY,
            [Process] nvarchar(255) NOT NULL,
            [output_item] nvarchar(255) NOT NULL,
            [recipe] nvarchar(255) NULL,
            [output_item_dec] nvarchar(255) NULL,
            [output_item_uom] nvarchar(50) NOT NULL,
            [batch_size] float NOT NULL,
            [output_item_location] nvarchar(255) NOT NULL,
            [input_item] nvarchar(255) NOT NULL,
            [input_item_desc] nvarchar(255) NULL,
            [input_item_uom] nvarchar(50) NOT NULL,
            [input_item_qt_per] float NOT NULL,
            [input_item_location] nvarchar(255) NOT NULL,
            [process_code] nvarchar(20) NULL,
            [no_series] nvarchar(20) NULL,
            [routing] nvarchar(20) NULL,
            [created_at] datetime NULL DEFAULT getdate(),
            [updated_at] datetime NULL DEFAULT getdate()
        )');
        foreach (['recipe', 'output_item', 'input_item', 'input_item_location', 'Process'] as $column) {
            DB::statement("CREATE INDEX [RecipeData_{$column}_index] ON [RecipeData] ([{$column}])");
        }
    }

    private function createProductionData(): void
    {
        if (Schema::hasTable('ProductionData')) {
            return;
        }

        DB::statement('CREATE TABLE [ProductionData] (
            [ID] int IDENTITY(1,1) NOT NULL PRIMARY KEY,
            [ProductionOrderNo] varchar(100) NOT NULL,
            [LineNo] int NOT NULL,
            [ItemNo] varchar(50) NOT NULL,
            [Quantity] decimal(18,2) NOT NULL,
            [UOM] varchar(10) NOT NULL,
            [LocationCode] varchar(50) NOT NULL,
            [BinCode] varchar(50) NULL,
            [UserName] varchar(100) NOT NULL,
            [Routing] varchar(50) NOT NULL,
            [DateTime] datetime NOT NULL,
            [Status] int NOT NULL DEFAULT 0,
            [FinishedProductionOrderNo] varchar(50) NULL,
            [ExternalDocumentNo] varchar(50) NULL,
            [TransactionDate] date NOT NULL,
            [Published] bit NOT NULL DEFAULT 0
        )');
        DB::statement('CREATE UNIQUE INDEX [ProductionData_order_line_unique] ON [ProductionData] ([ProductionOrderNo], [LineNo])');
        foreach (['ProductionOrderNo', 'ItemNo', 'LocationCode', 'Routing', 'TransactionDate'] as $column) {
            DB::statement("CREATE INDEX [ProductionData_{$column}_index] ON [ProductionData] ([{$column}])");
        }
    }
};
