<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('daily_stand_closure_exchanges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('daily_stand_closure_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sold_product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('returned_product_id')->constrained('products')->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_stand_closure_exchanges');
    }
};
