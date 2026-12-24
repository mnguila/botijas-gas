<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('daily_stand_closure_items', function (Blueprint $table) {
            $table->unsignedInteger('opening_full_quantity')->nullable();
            $table->unsignedInteger('opening_empty_quantity')->nullable();
            $table->unsignedInteger('opening_damaged_quantity')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('daily_stand_closure_items', fn (Blueprint $table) => $table->dropColumn([
            'opening_full_quantity', 'opening_empty_quantity', 'opening_damaged_quantity',
        ]));
    }
};
