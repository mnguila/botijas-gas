<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        if (DB::table('locations')->where('kind', 'warehouse')->exists()) return;

        $name = DB::table('locations')->where('name', 'Armazém central')->exists()
            ? 'Armazém central (vendas)' : 'Armazém central';
        DB::table('locations')->insert([
            'name' => $name,
            'kind' => 'warehouse',
            'is_sales_point' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Um posto com vendas ou utilizadores associados deve conservar o histórico.
    }
};
