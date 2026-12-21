<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->where('key', 'supplier-orders.warehouse')
            ->update(['label' => 'Confirmar receção de encomendas no armazém']);
    }

    public function down(): void
    {
        DB::table('permissions')->where('key', 'supplier-orders.warehouse')
            ->update(['label' => 'Confirmar saída e receção de encomendas no armazém']);
    }
};
