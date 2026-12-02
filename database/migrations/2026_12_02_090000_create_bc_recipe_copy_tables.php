<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A read-only copy of the recipes (production BOMs) BC uses, refreshed from BC on demand (BcRecipeCopy).
 * New tables only.
 */
class CreateBcRecipeCopyTables extends Migration
{
    public function up()
    {
        // One row per item, or per item and location when its stockkeeping unit has its own BOM.
        Schema::create('bc_recipes', function (Blueprint $table) {
            $table->id();
            $table->string('item_no', 20)->index();
            $table->string('item_description', 100)->nullable();
            $table->string('location_code', 10)->default('');  // '' = item card, for locations without their own BOM
            $table->string('variant_code', 10)->default('');
            $table->string('source', 10);                      // Item or SKU
            $table->string('replenishment', 20)->nullable();
            $table->string('routing_no', 20)->nullable();
            $table->string('base_unit', 10)->nullable();
            $table->boolean('item_blocked')->default(false);
            $table->string('bom_no', 20)->index();
            $table->string('bom_description', 100)->nullable();
            $table->string('bom_status', 20)->nullable();
            $table->string('version_code', 20)->default('');   // '' = the BOM itself
            $table->string('version_description', 100)->nullable();
            $table->string('version_status', 20)->nullable();
            $table->date('starting_date')->nullable();
            $table->string('unit_of_measure', 10)->nullable();
            $table->integer('line_count')->default(0);
        });

        // Lines of the BOM or version in use, valid today. Shared by every item that uses the BOM.
        Schema::create('bc_recipe_lines', function (Blueprint $table) {
            $table->id();
            $table->string('bom_no', 20);
            $table->string('version_code', 20)->default('');
            $table->integer('line_no');
            $table->string('type', 20)->nullable();
            $table->string('component_no', 20)->nullable()->index();
            $table->string('description', 100)->nullable();
            $table->string('variant_code', 10)->nullable();
            $table->string('unit_of_measure', 10)->nullable();
            $table->decimal('quantity_per', 38, 5)->default(0);
            $table->decimal('scrap_percent', 38, 5)->default(0);
            $table->string('location_code', 10)->nullable();
            $table->string('routing_link_code', 10)->nullable();
            $table->string('position', 10)->nullable();
            $table->date('starting_date')->nullable();
            $table->date('ending_date')->nullable();
            $table->index(['bom_no', 'version_code']);
        });

        Schema::create('bc_recipe_refreshes', function (Blueprint $table) {
            $table->id();
            $table->dateTime('refreshed_at');
            $table->string('refreshed_by', 100)->nullable();
            $table->string('source', 200);
            $table->integer('recipes');
            $table->integer('boms');
            $table->integer('lines');
            $table->decimal('seconds', 8, 1);
        });
    }

    public function down()
    {
        Schema::dropIfExists('bc_recipe_refreshes');
        Schema::dropIfExists('bc_recipe_lines');
        Schema::dropIfExists('bc_recipes');
    }
}
