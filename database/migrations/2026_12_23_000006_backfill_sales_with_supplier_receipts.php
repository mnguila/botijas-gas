<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        foreach (DB::table('products')->select('id', 'quantity')->get() as $product) {
            $id = (int) $product->id;
            if (DB::table('product_sales')->where('product_id', $id)
                    ->where(fn ($query) => $query->whereNotNull('cancelled_at')->orWhere('refunded_quantity', '>', 0))->exists()
                || DB::table('stock_damage_events')->where('product_id', $id)->where('kind', 'refund')->exists()) {
                continue;
            }
            $entries = DB::table('product_stock_entries')->where('product_id', $id)->where('stock_kind', 'full')->get();
            $receipts = DB::table('supplier_order_receipts as receipt')
                ->join('supplier_order_items as item', 'item.id', '=', 'receipt.supplier_order_item_id')
                ->where('item.product_id', $id)->select('receipt.*')->get();
            $sales = DB::table('product_sales')->where('product_id', $id)->get();
            if ($entries->isEmpty() || $sales->every(fn ($sale) => $sale->full_before !== null)) continue;
            $events = $entries->map(fn ($row) => ['date' => $row->created_at, 'kind' => 'entry', 'id' => $row->id, 'row' => $row])
                ->merge($receipts->map(fn ($row) => ['date' => $row->created_at, 'kind' => 'receipt', 'id' => $row->id, 'row' => $row]))
                ->merge($sales->map(fn ($row) => ['date' => $row->created_at, 'kind' => 'sale', 'id' => $row->id, 'row' => $row]))
                ->sortBy(fn ($event) => $event['date'].'|'.str_pad((string) $event['id'], 12, '0', STR_PAD_LEFT))
                ->values();
            $balance = 0;
            $snapshots = [];
            $valid = true;
            foreach ($events as $event) {
                $row = $event['row'];
                if ($event['kind'] === 'entry') {
                    $after = $balance + (int) $row->quantity_added - (int) $row->quantity_removed;
                    $valid = (int) $row->quantity_before === $balance && (int) $row->quantity_after === $after;
                } elseif ($event['kind'] === 'receipt') {
                    $after = $balance + (int) $row->quantity;
                    $valid = $row->full_before !== null && (int) $row->full_before === $balance && (int) $row->full_after === $after;
                } else {
                    $after = $balance - (int) $row->quantity;
                    $valid = $after >= 0 && ($row->full_before === null
                        || ((int) $row->full_before === $balance && (int) $row->full_after === $after));
                    if ($valid && $row->full_before === null) $snapshots[$row->id] = [$balance, $after];
                }
                if (! $valid) break;
                $balance = $after;
            }
            if (! $valid || $balance !== (int) $product->quantity) continue;
            foreach ($snapshots as $saleId => [$before, $after]) {
                DB::table('product_sales')->where('id', $saleId)->update(['full_before' => $before, 'full_after' => $after]);
            }
        }
    }

    public function down(): void
    {
        // Keep verified historical snapshots.
    }
};
