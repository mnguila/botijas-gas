<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('daily_stand_closure_items', fn (Blueprint $table) => $table->unsignedInteger('empty_stock_return_quantity')->default(0));
    }

    public function down(): void
    {
        Schema::table('daily_stand_closure_items', fn (Blueprint $table) => $table->dropColumn('empty_stock_return_quantity'));
    }
};
