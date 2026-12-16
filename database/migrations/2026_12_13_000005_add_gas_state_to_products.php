<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('has_gas')->default(true);
            $table->dropUnique(['brand', 'weight_kg']);
            $table->unique(['brand', 'weight_kg', 'has_gas']);
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['brand', 'weight_kg', 'has_gas']);
            $table->dropColumn('has_gas');
            $table->unique(['brand', 'weight_kg']);
        });
    }
};
