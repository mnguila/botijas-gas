<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('product_allocations', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancellation_reason', 500)->nullable();
        });

        Schema::create('product_allocation_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_allocation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('old_product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('new_product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('old_location_id')->constrained('locations')->restrictOnDelete();
            $table->foreignId('new_location_id')->constrained('locations')->restrictOnDelete();
            $table->unsignedInteger('old_quantity');
            $table->unsignedInteger('new_quantity');
            $table->string('reason', 500);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_allocation_revisions');
        Schema::table('product_allocations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelled_by_user_id');
            $table->dropColumn(['cancelled_at', 'cancellation_reason']);
        });
    }
};
