<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('product_sales', function (Blueprint $table) {
            foreach (['full_before', 'full_after', 'empty_before', 'empty_after',
                'received_full_before', 'received_full_after', 'received_empty_before', 'received_empty_after'] as $column) {
                $table->unsignedInteger($column)->nullable();
            }
        });

        // An old exchange can be reconstructed only if the returned model has no
        // other empty-stock movements. Leave ambiguous historical balances blank.
        foreach (DB::table('products')->select('id', 'empty_quantity')->get() as $product) {
            $id = (int) $product->id;
            if (DB::table('product_stock_entries')->where('product_id', $id)->where('stock_kind', 'empty')->exists()
                || DB::table('supplier_order_items')->where('product_id', $id)->exists()
                || DB::table('daily_stand_closure_items')->where('product_id', $id)
                    ->whereRaw('(empty_return_quantity > 0 OR empty_stock_return_quantity > 0)')->exists()
                || DB::table('product_sales')->where('product_id', $id)->where('empty_product_id', $id)->exists()) {
                continue;
            }
            $sales = DB::table('product_sales')->where('empty_product_id', $id)
                ->where('product_id', '!=', $id)->orderByDesc('id')->get();
            if ($sales->isEmpty() || $sales->contains(fn ($sale) => $sale->cancelled_at !== null || $sale->refunded_quantity > 0)) continue;
            if ($sales->sum('quantity') !== (int) $product->empty_quantity) continue;
            $after = (int) $product->empty_quantity;
            foreach ($sales as $sale) {
                DB::table('product_sales')->where('id', $sale->id)->update([
                    'received_empty_before' => $after - (int) $sale->quantity,
                    'received_empty_after' => $after,
                ]);
                $after -= (int) $sale->quantity;
            }
        }
    }

    public function down(): void
    {
        Schema::table('product_sales', fn (Blueprint $table) => $table->dropColumn([
            'full_before', 'full_after', 'empty_before', 'empty_after',
            'received_full_before', 'received_full_after', 'received_empty_before', 'received_empty_after',
        ]));
    }
};
