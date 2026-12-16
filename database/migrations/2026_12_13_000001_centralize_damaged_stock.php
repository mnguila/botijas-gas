<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::transaction(function () {
            // Preserve the total physical stock and each stand's available balance.
            foreach (DB::table('product_stand_stocks')->where('damaged_quantity', '>', 0)->orderBy('id')->get() as $stock) {
                if ($stock->quantity < $stock->damaged_quantity) {
                    throw new RuntimeException("O estoque da banca {$stock->id} tem mais botijas avariadas do que botijas físicas.");
                }
                DB::table('products')->where('id', $stock->product_id)
                    ->increment('damaged_quantity', $stock->damaged_quantity);
                DB::table('product_stand_stocks')->where('id', $stock->id)->update([
                    'quantity' => $stock->quantity - $stock->damaged_quantity,
                    'damaged_quantity' => 0,
                ]);
            }

            DB::table('permissions')->updateOrInsert(
                ['key' => 'damages.central.manage'],
                ['label' => config('access.permissions')['damages.central.manage'], 'updated_at' => now()]
            );
            $newId = DB::table('permissions')->where('key', 'damages.central.manage')->value('id');
            $oldIds = DB::table('permissions')->whereIn('key', ['products.manage', 'damages.replace'])->pluck('id');
            foreach (['permission_user' => 'user_id', 'access_group_permission' => 'access_group_id'] as $table => $ownerColumn) {
                foreach (DB::table($table)->whereIn('permission_id', $oldIds)->distinct()->pluck($ownerColumn) as $ownerId) {
                    DB::table($table)->insertOrIgnore([$ownerColumn => $ownerId, 'permission_id' => $newId]);
                }
            }
            $obsoleteIds = DB::table('permissions')->whereIn('key', ['damages.manage', 'damages.replace'])->pluck('id');
            foreach (['permission_user', 'access_group_permission'] as $table) {
                DB::table($table)->whereIn('permission_id', $obsoleteIds)->delete();
            }
            DB::table('permissions')->whereIn('id', $obsoleteIds)->delete();
        });
    }

    public function down(): void
    {
        // O histórico não permite reconstruir com segurança a localização original das avarias.
    }
};
