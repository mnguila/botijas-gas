<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('daily_stand_closure_items', function (Blueprint $table) {
            $table->unsignedInteger('digital_sold_quantity')->default(0);
            $table->unsignedInteger('digital_no_exchange_quantity')->default(0);
            $table->decimal('digital_sales_total', 12, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('daily_stand_closure_items', fn (Blueprint $table) =>
            $table->dropColumn(['digital_sold_quantity', 'digital_no_exchange_quantity', 'digital_sales_total']));
    }
};
