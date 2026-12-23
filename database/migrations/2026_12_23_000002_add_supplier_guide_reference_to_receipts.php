<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_order_receipts', fn (Blueprint $table) => $table->string('supplier_guide_reference', 100)->nullable());
    }

    public function down(): void
    {
        Schema::table('supplier_order_receipts', fn (Blueprint $table) => $table->dropColumn('supplier_guide_reference'));
    }
};
