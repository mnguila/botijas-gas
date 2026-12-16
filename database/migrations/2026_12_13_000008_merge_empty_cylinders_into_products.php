<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->unsignedInteger('empty_quantity')->default(0));
        Schema::table('product_stand_stocks', fn (Blueprint $table) => $table->unsignedInteger('empty_quantity')->default(0));
        Schema::table('product_stock_entries', fn (Blueprint $table) => $table->string('stock_kind', 10)->default('full'));

        DB::transaction(function () {
            $now = now();
            foreach (DB::table('products')->where('has_gas', false)->orderBy('id')->get() as $empty) {
                foreach (['product_sales', 'product_allocations', 'daily_stand_closure_items',
                    'allocation_request_items', 'stock_damage_events'] as $table) {
                    if (DB::table($table)->where('product_id', $empty->id)->exists()) {
                        throw new RuntimeException("O produto vazio {$empty->id} tem movimentos históricos que precisam de reconciliação antes da migração.");
                    }
                }
                if (DB::table('stock_damage_event_revisions')->where('old_product_id', $empty->id)
                    ->orWhere('new_product_id', $empty->id)->exists() || $empty->damaged_quantity > 0) {
                    throw new RuntimeException("O produto vazio {$empty->id} tem avarias históricas que precisam de reconciliação antes da migração.");
                }

                $full = DB::table('products')->where('brand', $empty->brand)
                    ->where('weight_kg', $empty->weight_kg)->where('has_gas', true)->first();
                if (! $full) {
                    $fullId = DB::table('products')->insertGetId([
                        'brand' => $empty->brand, 'weight_kg' => $empty->weight_kg,
                        'has_gas' => true, 'description' => $empty->description,
                        'quantity' => 0, 'empty_quantity' => 0, 'damaged_quantity' => 0,
                        'purchase_price' => 0, 'reseller_price' => 0, 'unit_price' => 0,
                        'unit_no_exchange_price' => 0, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $full = DB::table('products')->where('id', $fullId)->first();
                }
                if ($full->empty_quantity > 1000000000 - $empty->quantity) {
                    throw new RuntimeException("O estoque vazio de {$empty->brand} {$empty->weight_kg}Kg excede o limite.");
                }
                DB::table('products')->where('id', $full->id)->update([
                    'empty_quantity' => $full->empty_quantity + $empty->quantity,
                    'deleted_at' => $empty->deleted_at === null ? null : $full->deleted_at,
                    'updated_at' => $now,
                ]);

                foreach (DB::table('product_stand_stocks')->where('product_id', $empty->id)->get() as $stock) {
                    if ($stock->damaged_quantity > 0) {
                        throw new RuntimeException("O produto vazio {$empty->id} tem avarias numa banca.");
                    }
                    $existing = DB::table('product_stand_stocks')->where('product_id', $full->id)
                        ->where('location_id', $stock->location_id)->first();
                    if ($existing) {
                        DB::table('product_stand_stocks')->where('id', $existing->id)
                            ->update(['empty_quantity' => $existing->empty_quantity + $stock->quantity, 'updated_at' => $now]);
                        DB::table('product_stand_stocks')->where('id', $stock->id)->delete();
                    } else {
                        DB::table('product_stand_stocks')->where('id', $stock->id)->update([
                            'product_id' => $full->id, 'quantity' => 0,
                            'empty_quantity' => $stock->quantity, 'updated_at' => $now,
                        ]);
                    }
                }
                DB::table('product_stock_entries')->where('product_id', $empty->id)
                    ->update(['product_id' => $full->id, 'stock_kind' => 'empty']);
                DB::table('product_sales')->where('empty_product_id', $empty->id)
                    ->update(['empty_product_id' => $full->id]);
                DB::table('daily_stand_closure_items')->where('empty_product_id', $empty->id)
                    ->update(['empty_product_id' => $full->id]);
                DB::table('products')->where('id', $empty->id)->delete();
            }
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['brand', 'weight_kg', 'has_gas']);
            $table->dropColumn('has_gas');
            $table->unique(['brand', 'weight_kg']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('A fusão dos estoques de botijas não pode ser revertida sem reconstruir os movimentos posteriores.');
    }
};
