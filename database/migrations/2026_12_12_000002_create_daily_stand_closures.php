<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->unsignedInteger('empty_quantity')->default(0));

        Schema::create('daily_stand_closures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->date('business_date');
            $table->foreignId('sale_order_id')->nullable()->constrained('sale_orders')->restrictOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('paper_path')->nullable();
            $table->string('paper_name')->nullable();
            $table->text('note')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancellation_reason', 500)->nullable();
            $table->timestamps();
            $table->index(['location_id', 'business_date']);
        });

        Schema::create('daily_stand_closure_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('daily_stand_closure_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('sent_quantity');
            $table->unsignedInteger('sold_quantity');
            $table->unsignedInteger('full_return_quantity');
            $table->unsignedInteger('empty_return_quantity');
            $table->decimal('unit_price', 12, 2);
            $table->decimal('unit_cost', 12, 2);
            $table->timestamps();
            $table->unique(['daily_stand_closure_id', 'product_id'], 'daily_closure_product_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_stand_closure_items');
        Schema::dropIfExists('daily_stand_closures');
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('empty_quantity'));
    }
};
