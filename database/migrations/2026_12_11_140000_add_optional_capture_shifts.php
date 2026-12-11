<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('idt_transfers', fn(Blueprint $t) => $t->string('shift', 10)->nullable());
        Schema::table('choppings', fn(Blueprint $t) => $t->string('shift', 10)->nullable());
    }

    public function down(): void
    {
        Schema::table('choppings', fn(Blueprint $t) => $t->dropColumn('shift'));
        Schema::table('idt_transfers', fn(Blueprint $t) => $t->dropColumn('shift'));
    }
};
