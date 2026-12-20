<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::transaction(function () {
            foreach (['supplier-orders.request', 'supplier-orders.warehouse'] as $key) {
                DB::table('permissions')->updateOrInsert(
                    ['key' => $key],
                    ['label' => config('access.permissions')[$key], 'created_at' => now(), 'updated_at' => now()]
                );
            }

            $legacyId = DB::table('permissions')->where('key', 'supplier-orders.manage')->value('id');
            if (! $legacyId) return;

            $requestId = DB::table('permissions')->where('key', 'supplier-orders.request')->value('id');
            foreach (['permission_user' => 'user_id', 'access_group_permission' => 'access_group_id'] as $table => $ownerColumn) {
                foreach (DB::table($table)->where('permission_id', $legacyId)->pluck($ownerColumn) as $ownerId) {
                    DB::table($table)->insertOrIgnore([$ownerColumn => $ownerId, 'permission_id' => $requestId]);
                }
            }
            DB::table('permissions')->where('id', $legacyId)->delete();
        });
    }

    public function down(): void
    {
        // As atribuições podem ter sido personalizadas; não voltar a juntar as duas funções.
    }
};
