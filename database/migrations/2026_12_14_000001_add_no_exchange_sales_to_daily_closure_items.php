<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('daily_stand_closure_items', function (Blueprint $table) {
            $table->unsignedInteger('no_exchange_quantity')->default(0);
            $table->decimal('no_exchange_unit_price', 12, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('daily_stand_closure_items', function (Blueprint $table) {
            $table->dropColumn(['no_exchange_quantity', 'no_exchange_unit_price']);
        });
    }
};
