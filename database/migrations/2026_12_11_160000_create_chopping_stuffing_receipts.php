<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('chopping_stuffing_receipts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('chopping_row_id')->index();
            $t->string('target_kind', 12);
            $t->unsignedBigInteger('target_id');
            $t->unsignedBigInteger('idt_transfer_id')->unique();
            $t->decimal('quantity_kg', 18, 5);
            $t->timestamps();
        });
    }

    public function down(): void { Schema::dropIfExists('chopping_stuffing_receipts'); }
};
