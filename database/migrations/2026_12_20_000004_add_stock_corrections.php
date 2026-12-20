<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('product_stock_entries', function (Blueprint $table) {
            $table->unsignedInteger('quantity_removed')->default(0)->after('quantity_added');
        });
    }

    public function down(): void
    {
        Schema::table('product_stock_entries', fn (Blueprint $table) => $table->dropColumn('quantity_removed'));
    }
};
