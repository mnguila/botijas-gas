<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $oldId = DB::table('permissions')->where('key', 'expenses.summary.view')->value('id');
        foreach ([
            'expenses.daily.view' => 'Ver despesas diárias no dashboard',
            'expenses.monthly.view' => 'Ver despesas mensais no dashboard',
        ] as $key => $label) {
            DB::table('permissions')->updateOrInsert(['key' => $key], ['label' => $label, 'created_at' => now(), 'updated_at' => now()]);
        }

        if ($oldId) {
            $dailyId = DB::table('permissions')->where('key', 'expenses.daily.view')->value('id');
            $monthlyId = DB::table('permissions')->where('key', 'expenses.monthly.view')->value('id');
            foreach (['permission_user' => 'user_id', 'access_group_permission' => 'access_group_id'] as $table => $column) {
                $assignments = DB::table($table)->where('permission_id', $oldId)->pluck($column);
                foreach ($assignments as $assignedId) {
                    foreach ([$dailyId, $monthlyId] as $permissionId) {
                        DB::table($table)->insertOrIgnore([$column => $assignedId, 'permission_id' => $permissionId]);
                    }
                }
            }
            DB::table('permissions')->where('id', $oldId)->delete();
        }
    }

    public function down(): void
    {
        // As atribuições individuais já podem ser diferentes; não devem ser fundidas novamente.
    }
};
