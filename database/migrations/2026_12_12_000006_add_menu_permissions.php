<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::transaction(function () {
            foreach ([
                'sales.closings.manage' => ['sales.unit.create'],
                'damages.manage' => ['products.manage', 'sales.unit.create'],
            ] as $key => $legacyKeys) {
                DB::table('permissions')->updateOrInsert(
                    ['key' => $key],
                    ['label' => $key === 'damages.manage'
                        ? 'Registar avarias e consultar botijas avariadas'
                        : config('access.permissions')[$key], 'updated_at' => now()]
                );
                $newId = DB::table('permissions')->where('key', $key)->value('id');
                $legacyIds = DB::table('permissions')->whereIn('key', $legacyKeys)->pluck('id');

                foreach (['permission_user' => 'user_id', 'access_group_permission' => 'access_group_id'] as $table => $ownerColumn) {
                    $owners = DB::table($table)->whereIn('permission_id', $legacyIds)->distinct()->pluck($ownerColumn);
                    foreach ($owners as $ownerId) {
                        DB::table($table)->insertOrIgnore([$ownerColumn => $ownerId, 'permission_id' => $newId]);
                    }
                }
            }
        });
    }

    public function down(): void
    {
        // As atribuições podem ter sido personalizadas; não as remover numa reversão.
    }
};
