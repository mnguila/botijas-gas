<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_order_receipts', function (Blueprint $table) {
            $table->unsignedInteger('full_before')->nullable();
            $table->unsignedInteger('full_after')->nullable();
            $table->unsignedInteger('empty_before')->nullable();
            $table->unsignedInteger('empty_after')->nullable();
        });

        // Reconstrói apenas produtos cujo saldo físico é explicado integralmente
        // por entradas/correções e receções, sem vendas, fechos ou trocas.
        foreach (DB::table('products')->select('id', 'quantity', 'empty_quantity')->get() as $product) {
            $id = $product->id;
            if (DB::table('product_sales')->where('product_id', $id)->exists()
                || DB::table('daily_stand_closure_items')->where('product_id', $id)->exists()
                || DB::table('stock_damage_events')->where('product_id', $id)
                    ->whereIn('kind', ['exchange', 'refund', 'supplier_replacement'])->exists()) continue;

            $entries = DB::table('product_stock_entries')->where('product_id', $id)
                ->get(['id', 'created_at', 'stock_kind', 'quantity_added', 'quantity_removed']);
            $receipts = DB::table('supplier_order_receipts as receipt')
                ->join('supplier_order_items as item', 'item.id', '=', 'receipt.supplier_order_item_id')
                ->where('item.product_id', $id)->get(['receipt.id', 'receipt.received_at', 'receipt.quantity']);
            if ($receipts->isEmpty()) continue;

            $fullExpected = $entries->where('stock_kind', 'full')->sum(fn ($row) => $row->quantity_added - $row->quantity_removed) + $receipts->sum('quantity');
            $emptyExpected = $entries->where('stock_kind', 'empty')->sum(fn ($row) => $row->quantity_added - $row->quantity_removed) - $receipts->sum('quantity');
            if ($fullExpected !== (int) $product->quantity || $emptyExpected !== (int) $product->empty_quantity) continue;

            $events = $entries->map(fn ($row) => ['kind' => 'entry', 'date' => $row->created_at, 'id' => $row->id, 'row' => $row])
                ->concat($receipts->map(fn ($row) => ['kind' => 'receipt', 'date' => $row->received_at, 'id' => $row->id, 'row' => $row]))
                ->sortBy(fn ($event) => $event['date'].'|'.($event['kind'] === 'entry' ? '0' : '1').'|'.str_pad((string) $event['id'], 12, '0', STR_PAD_LEFT));
            $full = 0;
            $empty = 0;
            $snapshots = [];
            foreach ($events as $event) {
                $row = $event['row'];
                if ($event['kind'] === 'entry') {
                    $delta = (int) $row->quantity_added - (int) $row->quantity_removed;
                    if ($row->stock_kind === 'empty') $empty += $delta;
                    else $full += $delta;
                } else {
                    $beforeFull = $full;
                    $beforeEmpty = $empty;
                    $full += (int) $row->quantity;
                    $empty -= (int) $row->quantity;
                    $snapshots[$row->id] = [$beforeFull, $full, $beforeEmpty, $empty];
                }
                if ($full < 0 || $empty < 0) { $snapshots = []; break; }
            }
            if ($full !== (int) $product->quantity || $empty !== (int) $product->empty_quantity) continue;
            foreach ($snapshots as $receiptId => [$fullBefore, $fullAfter, $emptyBefore, $emptyAfter]) {
                DB::table('supplier_order_receipts')->where('id', $receiptId)->update([
                    'full_before' => $fullBefore, 'full_after' => $fullAfter,
                    'empty_before' => $emptyBefore, 'empty_after' => $emptyAfter,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('supplier_order_receipts', fn (Blueprint $table) => $table->dropColumn([
            'full_before', 'full_after', 'empty_before', 'empty_after',
        ]));
    }
};
