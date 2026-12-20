<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('supplier_orders', fn (Blueprint $table) => $table->string('supplier_name', 150)->nullable()->change());
    }

    public function down(): void
    {
        DB::table('supplier_orders')->whereNull('supplier_name')->update(['supplier_name' => 'Não indicado']);
        Schema::table('supplier_orders', fn (Blueprint $table) => $table->string('supplier_name', 150)->nullable(false)->change());
    }
};
