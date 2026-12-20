<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('supplier_orders', function (Blueprint $table) {
            $table->id();
            $table->string('supplier_name', 150);
            $table->string('reference', 150)->nullable();
            $table->string('status', 20)->default('draft');
            $table->text('note')->nullable();
            $table->foreignId('created_by_user_id')->constrained('users');
            $table->foreignId('sent_by_user_id')->nullable()->constrained('users');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });
        Schema::create('supplier_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_order_id')->constrained('supplier_orders');
            $table->foreignId('product_id')->constrained('products');
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('received_quantity')->default(0);
            $table->timestamps();
            $table->unique(['supplier_order_id', 'product_id']);
        });
        Schema::create('supplier_order_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_order_item_id')->constrained('supplier_order_items');
            $table->unsignedInteger('quantity');
            $table->foreignId('created_by_user_id')->constrained('users');
            $table->timestamp('received_at');
            $table->timestamps();
        });

        DB::table('permissions')->updateOrInsert(
            ['key' => 'supplier-orders.manage'],
            ['label' => 'Gerir encomendas de botijas ao fornecedor', 'created_at' => now(), 'updated_at' => now()]
        );
        $newId = DB::table('permissions')->where('key', 'supplier-orders.manage')->value('id');
        $productId = DB::table('permissions')->where('key', 'products.manage')->value('id');
        if ($productId) {
            foreach (['access_group_permission', 'permission_user'] as $pivot) {
                $ownerKey = $pivot === 'access_group_permission' ? 'access_group_id' : 'user_id';
                $owners = DB::table($pivot)->where('permission_id', $productId)->pluck($ownerKey);
                foreach ($owners as $owner) {
                    DB::table($pivot)->updateOrInsert([$ownerKey => $owner, 'permission_id' => $newId]);
                }
            }
        }
    }

    public function down(): void
    {
        $permissionId = DB::table('permissions')->where('key', 'supplier-orders.manage')->value('id');
        if ($permissionId) {
            DB::table('access_group_permission')->where('permission_id', $permissionId)->delete();
            DB::table('permission_user')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }
        Schema::dropIfExists('supplier_order_receipts');
        Schema::dropIfExists('supplier_order_items');
        Schema::dropIfExists('supplier_orders');
    }
};
