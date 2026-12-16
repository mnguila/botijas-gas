<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        foreach (['products.manage', 'access.grant.botijas', 'access.grant.clientes', 'access.grant.acessos'] as $key) {
            DB::table('permissions')->where('key', $key)->update([
                'label' => config('access.permissions')[$key],
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        foreach ([
            'products.manage' => 'Gerir produtos e dashboard',
            'access.grant.botijas' => 'Atribuir acessos do módulo Vendas de botijas',
            'access.grant.clientes' => 'Atribuir acessos do módulo Gestão de Clientes',
            'access.grant.acessos' => 'Atribuir acessos do módulo Gestão de acessos',
        ] as $key => $label) {
            DB::table('permissions')->where('key', $key)->update(['label' => $label, 'updated_at' => now()]);
        }
    }
};
