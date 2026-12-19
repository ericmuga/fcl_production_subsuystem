<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Most screens show "today", but these tables had no index on their date, so
 * every page load read the whole table (6.6 million rows for chopping_lines).
 *
 * A table cannot be written to while its index is built: run this when no one
 * is weighing.
 */
return new class extends Migration
{
    private const INDEXES = [
        'chopping_lines' => [['chopping_id', 'created_at'], ['created_at']],
        'choppings' => [['created_at']],
        'slaughter_data' => [['created_at']],
        'beheading_data' => [['created_at']],
        'butchery_data' => [['created_at']],
        'deboned_data' => [['created_at']],
        'production_lines' => [['created_at']],
        'sausage_entries' => [['created_at']],
        'missing_slap_data' => [['created_at']],
        'receipts' => [['slaughter_date']],
        'idt_transfers' => [['filter1']],
    ];

    public function up()
    {
        foreach (self::INDEXES as $table => $indexes) {
            foreach ($indexes as $columns) {
                if (!$this->indexed($table, $columns)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns));
                }
            }
        }
    }

    public function down()
    {
        foreach (self::INDEXES as $table => $indexes) {
            foreach ($indexes as $columns) {
                $name = $table . '_' . implode('_', $columns) . '_index';
                if (DB::selectOne('SELECT 1 AS found FROM sys.indexes WHERE object_id = OBJECT_ID(?) AND name = ?', [$table, $name])) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
                }
            }
        }
    }

    /** Whether some index of the table already starts with these columns. */
    private function indexed(string $table, array $columns): bool
    {
        $indexes = DB::select(
            "SELECT STRING_AGG(c.name, ',') WITHIN GROUP (ORDER BY ic.key_ordinal) AS cols
             FROM sys.index_columns ic JOIN sys.columns c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
             WHERE ic.object_id = OBJECT_ID(?) AND ic.key_ordinal > 0 GROUP BY ic.index_id",
            [$table]
        );

        return collect($indexes)->contains(fn ($index) => str_starts_with($index->cols . ',', implode(',', $columns) . ','));
    }
};
