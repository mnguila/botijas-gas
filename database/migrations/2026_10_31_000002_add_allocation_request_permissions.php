<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        foreach (['allocations.request' => 'Solicitar botijas para a banca', 'allocations.approve' => 'Aprovar pedidos de botijas',
            'allocations.dispatch' => 'Registar saída e gerar guia de estoque',
            'allocations.receive' => 'Confirmar entrega na banca com comprovativo'] as $key => $label) {
            DB::table('permissions')->updateOrInsert(['key' => $key], ['label' => $label]);
        }
    }

    public function down(): void
    {
        DB::table('permissions')->whereIn('key', ['allocations.request', 'allocations.approve', 'allocations.dispatch', 'allocations.receive'])->delete();
    }
};
