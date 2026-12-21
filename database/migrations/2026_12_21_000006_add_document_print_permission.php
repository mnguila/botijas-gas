<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->updateOrInsert(
            ['key' => 'documents.print'],
            ['label' => 'Imprimir documentos e relatórios', 'created_at' => now(), 'updated_at' => now()]
        );
    }

    public function down(): void
    {
        // As atribuições podem ter sido personalizadas; não as remover numa reversão.
    }
};
