<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('daily_stand_closures', fn (Blueprint $table) => $table->text('difference_reason')->nullable());
    }

    public function down(): void
    {
        Schema::table('daily_stand_closures', fn (Blueprint $table) => $table->dropColumn('difference_reason'));
    }
};
