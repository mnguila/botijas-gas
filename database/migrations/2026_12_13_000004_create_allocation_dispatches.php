<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('allocation_dispatches', function (Blueprint $table) {
            $table->id();
            $table->string('truck_plate', 30);
            $table->string('driver_name', 100);
            $table->string('note', 255)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::table('product_allocations', function (Blueprint $table) {
            $table->foreignId('allocation_dispatch_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('product_allocations', fn (Blueprint $table) => $table->dropConstrainedForeignId('allocation_dispatch_id'));
        Schema::dropIfExists('allocation_dispatches');
    }
};
