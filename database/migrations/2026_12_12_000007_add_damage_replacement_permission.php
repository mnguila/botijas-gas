<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::transaction(function () {
            DB::table('permissions')->where('key', 'damages.manage')
                ->update(['label' => 'Registar avarias e consultar botijas avariadas', 'updated_at' => now()]);
            DB::table('permissions')->updateOrInsert(
                ['key' => 'damages.replace'],
                ['label' => 'Confirmar trocas de botijas avariadas pelo fornecedor', 'updated_at' => now()]
            );
            $newId = DB::table('permissions')->where('key', 'damages.replace')->value('id');
            $oldId = DB::table('permissions')->where('key', 'products.manage')->value('id');
            if (! $oldId) return;

            foreach (['permission_user' => 'user_id', 'access_group_permission' => 'access_group_id'] as $table => $ownerColumn) {
                foreach (DB::table($table)->where('permission_id', $oldId)->pluck($ownerColumn) as $ownerId) {
                    DB::table($table)->insertOrIgnore([$ownerColumn => $ownerId, 'permission_id' => $newId]);
                }
            }
        });
    }

    public function down(): void
    {
        // As atribuições podem ter sido personalizadas; não as remover numa reversão.
    }
};
