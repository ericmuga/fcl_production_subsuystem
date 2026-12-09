<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stuffing batches sent to BC as one order per step: the unique batch ID of each weighing, the aggregated orders,
 * and the send batches (system send ID) that mark everything sent together.
 */
class CreateAggregatedProductionOrders extends Migration
{
    public function up(): void
    {
        Schema::create('bc_send_batches', function (Blueprint $t) {
            $t->id();
            $t->string('send_id', 30)->nullable()->unique();     // SB<yymmdd>-<id>
            $t->string('sent_by', 50)->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->integer('batches')->default(0);
            $t->integer('orders')->default(0);
            $t->integer('staged')->default(0);
            $t->integer('rejected')->default(0);
            $t->integer('errors')->default(0);
            $t->timestamps();
        });

        Schema::create('aggregated_production_orders', function (Blueprint $t) {
            $t->id();
            $t->string('production_order_no', 50)->nullable()->unique();
            $t->string('send_id', 30)->index();
            $t->string('batch_uid', 80)->index();
            $t->string('batch_no', 50);
            $t->string('packed_item', 30);
            $t->integer('step');
            $t->string('process', 50)->nullable();
            $t->string('routing', 50)->nullable();
            $t->string('recipe', 60)->nullable();
            $t->string('external_document_no', 60)->nullable();
            $t->string('plan_order_no', 20)->nullable();
            $t->string('item_no', 30);
            $t->decimal('quantity', 18, 5);
            $t->string('uom', 10)->nullable();
            $t->string('location_code', 20)->nullable();
            $t->string('bin_code', 20)->nullable();
            $t->date('transaction_date')->nullable();
            $t->string('transaction_id', 120)->nullable()->index();
            $t->integer('weighings')->default(0);
            $t->text('source_orders')->nullable();
            $t->string('bc_status', 20)->default('new');
            $t->string('bc_status_message', 250)->nullable();
            $t->dateTime('bc_staged_at')->nullable();
            $t->string('finished_order_no', 30)->nullable();
            $t->timestamps();
        });

        Schema::create('aggregated_production_order_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('aggregated_order_id')->index();
            $t->integer('line_no');
            $t->string('line_type', 12);
            $t->string('item_no', 30);
            $t->decimal('quantity', 18, 5);
            $t->string('uom', 10)->nullable();
            $t->string('location_code', 20)->nullable();
            $t->string('bin_code', 20)->nullable();
        });

        Schema::table('generated_production_orders', function (Blueprint $t) {
            $t->string('batch_uid', 80)->nullable();
            $t->string('aggregated_order_no', 50)->nullable();
            $t->string('send_id', 30)->nullable();
            $t->index('batch_uid');
            $t->index('aggregated_order_no');
        });
    }

    public function down(): void
    {
        Schema::table('generated_production_orders', function (Blueprint $t) {
            $t->dropIndex(['batch_uid']);
            $t->dropIndex(['aggregated_order_no']);
        });
        Schema::table('generated_production_orders', function (Blueprint $t) {
            $t->dropColumn(['batch_uid', 'aggregated_order_no', 'send_id']);
        });
        Schema::dropIfExists('aggregated_production_order_lines');
        Schema::dropIfExists('aggregated_production_orders');
        Schema::dropIfExists('bc_send_batches');
    }
}
