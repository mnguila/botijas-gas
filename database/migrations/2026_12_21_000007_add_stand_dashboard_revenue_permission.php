<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->updateOrInsert(
            ['key' => 'dashboard.stands.sales.view'],
            ['label' => 'Ver vendas diárias por banca no dashboard', 'created_at' => now(), 'updated_at' => now()]
        );
    }

    public function down(): void
    {
        // As atribuições podem ter sido personalizadas; não as remover numa reversão.
    }
};
