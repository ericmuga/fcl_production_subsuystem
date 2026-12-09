<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Combined recipes (stuffing ... packing folded into one) and the combined production orders made from them.
 * New tables only: no existing table is altered. RecipeData and recipe_data_draft are only read.
 */
return new class extends Migration
{
    public function up(): void
    {
        // "To": one header per packed item + dispatch location + stuffing mass.
        Schema::create('combined_recipes', function (Blueprint $t) {
            $t->id();
            $t->string('code', 60)->unique();
            $t->string('packed_item', 30);
            $t->string('description', 255)->nullable();
            $t->string('uom', 20);
            $t->decimal('batch_size', 18, 5);
            $t->string('location_code', 20);
            $t->string('packed_from', 20)->nullable();      // where packing draws its product from (transfer_from)
            $t->string('mass_item', 30)->nullable();
            $t->string('filled_item', 30)->nullable();      // stuffed item no longer made as a separate item
            $t->decimal('mass_qty', 18, 8)->default(0);     // mass per batch_size of output
            $t->string('packing_recipe', 50);
            $t->string('steps', 255);                       // Stuffing 1230N06 > Packing 1230S49
            $t->string('status', 12);                       // ok | review | excluded (only ok is used for orders)
            $t->text('issues')->nullable();
            $t->string('source_table', 50);
            $t->timestamps();
            $t->index(['packed_item', 'location_code', 'status']);
            $t->index(['mass_item', 'status']);
        });

        Schema::create('combined_recipe_lines', function (Blueprint $t) {
            $t->id();
            $t->string('code', 60);
            $t->integer('line_no');
            $t->string('input_item', 30);
            $t->string('description', 255)->nullable();
            $t->string('uom', 20)->nullable();
            $t->decimal('qty_per', 18, 8);
            $t->string('location_code', 20)->nullable();
            $t->string('process', 100);                     // step the line comes from
            $t->string('basis', 10);                        // mass (weighed) | input (scales with mass) | output
            $t->timestamps();
            $t->unique(['code', 'line_no']);
        });

        // "From": every source recipe line behind a combined recipe, with the factor applied to it.
        Schema::create('combined_recipe_sources', function (Blueprint $t) {
            $t->id();
            $t->string('code', 60);
            $t->integer('seq');
            $t->integer('to_line_no')->nullable();          // null = folded away or not used
            $t->integer('parent_seq')->nullable();          // the line this step was folded into
            $t->string('used_as', 20);                      // used | folded | duplicate
            $t->integer('source_id');
            $t->string('process', 100);
            $t->string('recipe', 50)->nullable();
            $t->string('output_item', 30);
            $t->decimal('batch_size', 18, 5);
            $t->string('output_location', 20)->nullable();
            $t->string('input_item', 30);
            $t->string('description', 255)->nullable();
            $t->string('uom', 20)->nullable();
            $t->decimal('qty_per', 18, 8);
            $t->string('location_code', 20)->nullable();
            $t->decimal('factor', 18, 10);
            $t->timestamps();
            $t->unique(['code', 'seq']);
        });

        Schema::create('combined_orders', function (Blueprint $t) {
            $t->id();
            $t->string('order_no', 20)->nullable()->index();   // WC<id>
            $t->string('plan_no', 20)->nullable()->index();
            $t->date('plan_date');
            $t->date('production_date');
            $t->string('shift', 10)->nullable();
            $t->string('batch_no', 30);                     // 30L14
            $t->integer('batch_seq');
            $t->string('planned_item', 30);
            $t->string('item_no', 30);
            $t->string('mass_item', 30);
            $t->string('recipe_code', 60);
            $t->decimal('planned_kg', 18, 5);
            $t->decimal('input_kg', 18, 5)->default(0);
            $t->decimal('output_kg', 18, 5)->default(0);
            $t->string('status', 12)->default('pending');   // pending | stuffed | closed | cancelled
            $t->string('note', 250)->nullable();
            $t->dateTime('converted_at')->nullable();
            $t->unsignedBigInteger('converted_by')->nullable();
            $t->dateTime('closed_at')->nullable();
            $t->unsignedBigInteger('closed_by')->nullable();
            $t->timestamps();
            $t->index(['status', 'production_date']);
            $t->index(['batch_no', 'item_no', 'status']);
        });
        // The number runs per mass and day, as on the floor (30L1 exists once under each mass).
        DB::statement("CREATE UNIQUE INDEX combined_orders_batch_unique ON combined_orders (mass_item, production_date, batch_seq) WHERE status <> 'cancelled'");

        // BC plan batches an order covers (several after combining). A batch belongs to one order at a time.
        Schema::create('combined_order_batches', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('order_id')->index();
            $t->string('batch_code', 30)->unique();
            $t->decimal('quantity_base', 18, 5);
            $t->timestamps();
        });

        // What the two stations capture; each is also an idt_transfers line, as today.
        Schema::create('combined_order_weighings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('order_id')->index();
            $t->string('role', 10);                         // input | output
            $t->unsignedBigInteger('idt_transfer_id')->unique();
            $t->string('item_no', 30);
            $t->string('location_code', 20)->nullable();
            $t->decimal('kg', 18, 5);
            $t->string('shift', 10)->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->timestamps();
        });

        Schema::create('combined_settings', function (Blueprint $t) {
            $t->string('key', 50)->primary();
            $t->string('value', 100);
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
        DB::table('combined_settings')->insert(['key' => 'batch_multiple', 'value' => '1', 'created_at' => now(), 'updated_at' => now()]);

        // Chopping runs made from the packing plans, and every run closed against them.
        Schema::create('chopping_plan_runs', function (Blueprint $t) {
            $t->id();
            $t->date('plan_date');
            $t->string('mass_item', 30);
            $t->string('template_no', 30)->nullable();      // null = the recipe has no chopping template
            $t->integer('run_seq');
            $t->decimal('planned_kg', 18, 5)->default(0);   // 0 = run started without a plan
            $t->decimal('full_run_kg', 18, 5)->default(0);
            $t->string('status', 12)->default('pending');   // pending | started | done
            $t->unsignedBigInteger('chopping_row_id')->nullable()->index(); // choppings.id: run numbers restart every day
            $t->string('chopping_id', 50)->nullable();
            $t->decimal('actual_kg', 18, 5)->nullable();
            $t->timestamps();
            $t->index(['plan_date', 'mass_item', 'status']);
        });
    }

    public function down(): void
    {
        foreach (['chopping_plan_runs', 'combined_settings', 'combined_order_weighings', 'combined_order_batches', 'combined_orders',
            'combined_recipe_sources', 'combined_recipe_lines', 'combined_recipes'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
