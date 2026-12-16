<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::transaction(function () {
            $ids = DB::table('permissions')->whereIn('key', [
                'allocations.request', 'allocations.approve', 'allocations.dispatch', 'allocations.receive',
            ])->pluck('id');
            DB::table('permission_user')->whereIn('permission_id', $ids)->delete();
            DB::table('access_group_permission')->whereIn('permission_id', $ids)->delete();
            DB::table('permissions')->whereIn('id', $ids)->delete();
        });
    }

    public function down(): void
    {
        // Atribuições antigas não são restauradas automaticamente.
    }
};
