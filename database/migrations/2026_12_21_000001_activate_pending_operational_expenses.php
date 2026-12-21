<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('operational_expenses')->where('status', 'pending')->update(['status' => 'approved']);
        DB::table('permissions')->where('key', 'expenses.approve')->update(['label' => 'Anular despesas operacionais']);
    }

    public function down(): void
    {
        // Não é possível distinguir as despesas que já estavam aprovadas das antigas pendentes.
    }
};
