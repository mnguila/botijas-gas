<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('product_sales', fn (Blueprint $table) => $table->foreignId('empty_product_id')->nullable()->constrained('products')->restrictOnDelete());
        Schema::table('daily_stand_closure_items', fn (Blueprint $table) => $table->foreignId('empty_product_id')->nullable()->constrained('products')->restrictOnDelete());

        DB::transaction(function () {
            $now = now();
            $fullProducts = DB::table('products')->where('has_gas', true)->orderBy('id')->get();
            foreach ($fullProducts as $full) {
                $closureIds = DB::table('daily_stand_closure_items')->where('product_id', $full->id)
                    ->where('empty_return_quantity', '>', 0)->pluck('id');
                if ((int) $full->empty_quantity === 0 && $closureIds->isEmpty()) continue;

                $empty = DB::table('products')->where('brand', $full->brand)
                    ->where('weight_kg', $full->weight_kg)->where('has_gas', false)->first();
                $emptyId = $empty?->id ?? DB::table('products')->insertGetId([
                    'brand' => $full->brand, 'weight_kg' => $full->weight_kg,
                    'has_gas' => false, 'quantity' => 0, 'damaged_quantity' => 0,
                    'purchase_price' => 0, 'reseller_price' => 0, 'unit_price' => 0,
                    'description' => 'Botija vazia recebida em vendas de botijas com gás',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                if ($full->empty_quantity > 0) {
                    $previous = (int) ($empty?->quantity ?? 0);
                    if ($previous > 1000000000 - $full->empty_quantity) {
                        throw new RuntimeException("Estoque de botijas vazias excede o limite para o produto {$full->id}.");
                    }
                    DB::table('products')->where('id', $emptyId)->update([
                        'quantity' => $previous + $full->empty_quantity,
                        'deleted_at' => null, 'updated_at' => $now,
                    ]);
                    DB::table('product_stock_entries')->insert([
                        'product_id' => $emptyId, 'created_by_user_id' => null,
                        'quantity_added' => $full->empty_quantity, 'damaged_quantity_added' => 0,
                        'quantity_before' => $previous, 'quantity_after' => $previous + $full->empty_quantity,
                        'source' => 'legacy_empty', 'note' => 'Vazias devolvidas antes da separação de produtos',
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
                if ($closureIds->isNotEmpty()) {
                    DB::table('daily_stand_closure_items')->whereIn('id', $closureIds)
                        ->update(['empty_product_id' => $emptyId]);
                    $orderIds = DB::table('daily_stand_closures')
                        ->whereIn('id', DB::table('daily_stand_closure_items')->whereIn('id', $closureIds)
                            ->select('daily_stand_closure_id'))
                        ->whereNotNull('sale_order_id')->pluck('sale_order_id');
                    if ($orderIds->isNotEmpty()) {
                        DB::table('product_sales')->whereIn('sale_order_id', $orderIds)
                            ->where('product_id', $full->id)->update(['empty_product_id' => $emptyId]);
                    }
                }
            }
        });

        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('empty_quantity'));
    }

    public function down(): void
    {
        throw new RuntimeException('A separação do estoque de botijas vazias não pode ser revertida sem perder movimentos posteriores.');
    }
};
