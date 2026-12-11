<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('choppings', function (Blueprint $t) {
            $t->string('plan_order_no', 50)->nullable()->index();
            $t->date('workdate')->nullable();
            $t->decimal('output_kg', 18, 3)->nullable();
        });
        Schema::create('station_meter_readings', function (Blueprint $t) {
            $t->id();
            $t->string('station', 12);
            $t->unsignedBigInteger('order_id');
            $t->string('plan_no', 50)->nullable();
            $t->string('machine', 50);
            $t->decimal('starting_value', 18, 3)->nullable();
            $t->decimal('ending_value', 18, 3)->nullable();
            $t->unsignedBigInteger('user_id');
            $t->timestamps();
            $t->unique(['station', 'order_id']);
            $t->index(['machine', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('station_meter_readings');
        Schema::table('choppings', function (Blueprint $t) {
            $t->dropColumn(['plan_order_no', 'workdate', 'output_kg']);
        });
    }
};
