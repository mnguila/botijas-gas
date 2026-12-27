<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_allocations', function (Blueprint $table) {
            $table->date('allocation_date')->nullable()->index();
        });

        DB::table('product_allocations')->update(['allocation_date' => DB::raw('DATE(created_at)')]);
    }

    public function down(): void
    {
        Schema::table('product_allocations', fn (Blueprint $table) => $table->dropColumn('allocation_date'));
    }
};
