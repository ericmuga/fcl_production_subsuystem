<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('upstream_orders', function (Blueprint $t) {
            $t->id();
            $t->string('process', 12);
            $t->string('source_key', 255)->unique();
            $t->string('plan_no', 50)->index();
            $t->date('workdate')->index();
            $t->string('item_no', 50);
            $t->string('input_item', 50)->nullable();
            $t->string('recipe_code', 50)->nullable();
            $t->string('batch_no', 50);
            $t->text('batch_codes');
            $t->text('source_ids')->nullable();
            $t->decimal('planned_kg', 18, 5);
            $t->decimal('input_kg', 18, 5)->default(0);
            $t->decimal('output_kg', 18, 5)->default(0);
            $t->string('status', 12)->default('planned');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        Schema::create('packing_plan_transfers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('transfer_id');
            $t->string('plan_no', 50)->index();
            $t->string('incoming_kind', 12);
            $t->unsignedBigInteger('incoming_id');
            $t->text('batch_codes');
            $t->decimal('quantity_kg', 18, 5);
            $t->timestamps();
            $t->unique(['transfer_id', 'incoming_kind', 'incoming_id']);
        });
        Schema::table('choppings', fn(Blueprint $t) => $t->unsignedBigInteger('upstream_order_id')->nullable()->index());
        // Two 80 kg batches are the normal run; operators can still choose another multiple.
        \Illuminate\Support\Facades\DB::table('combined_settings')->where('key', 'batch_multiple')->where('value', '1')->update(['value' => '2']);
    }

    public function down(): void
    {
        Schema::table('choppings', fn(Blueprint $t) => $t->dropColumn('upstream_order_id'));
        Schema::dropIfExists('packing_plan_transfers');
        Schema::dropIfExists('upstream_orders');
    }
};
