<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('customers', fn (Blueprint $table) => $table->decimal('wholesale_discount', 12, 2)->default(0));
        Schema::table('product_sales', fn (Blueprint $table) => $table->decimal('unit_discount', 12, 2)->default(0));
    }

    public function down(): void
    {
        Schema::table('product_sales', fn (Blueprint $table) => $table->dropColumn('unit_discount'));
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn('wholesale_discount'));
    }
};
