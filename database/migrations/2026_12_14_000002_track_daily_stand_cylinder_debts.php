<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('product_stand_stocks', function (Blueprint $table) {
            $table->unsignedInteger('debt_quantity')->default(0);
        });
        Schema::table('daily_stand_closure_items', function (Blueprint $table) {
            $table->unsignedInteger('debt_before_quantity')->nullable();
            $table->unsignedInteger('debt_after_quantity')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('daily_stand_closure_items', function (Blueprint $table) {
            $table->dropColumn(['debt_before_quantity', 'debt_after_quantity']);
        });
        Schema::table('product_stand_stocks', function (Blueprint $table) {
            $table->dropColumn('debt_quantity');
        });
    }
};
