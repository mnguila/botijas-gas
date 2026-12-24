<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        foreach (DB::table('products')->select('id', 'quantity')->get() as $product) {
            $id = (int) $product->id;
            if (DB::table('supplier_order_items')->where('product_id', $id)->exists()
                || DB::table('stock_damage_events')->where('product_id', $id)->exists()
                || DB::table('product_sales')->where('product_id', $id)
                    ->where(fn ($query) => $query->whereNotNull('cancelled_at')->orWhere('refunded_quantity', '>', 0))->exists()) {
                continue;
            }
            $entries = DB::table('product_stock_entries')->where('product_id', $id)
                ->where('stock_kind', 'full')->get();
            $sales = DB::table('product_sales')->where('product_id', $id)->get();
            if ($entries->isEmpty() || $sales->isEmpty()) continue;

            $events = $entries->map(fn ($entry) => ['date' => $entry->created_at, 'kind' => 'entry', 'id' => $entry->id, 'row' => $entry])
                ->merge($sales->map(fn ($sale) => ['date' => $sale->created_at, 'kind' => 'sale', 'id' => $sale->id, 'row' => $sale]))
                ->sortBy(fn ($event) => $event['date'].'|'.($event['kind'] === 'entry' ? '0' : '1').'|'.str_pad((string) $event['id'], 12, '0', STR_PAD_LEFT))
                ->values();
            $balance = 0;
            $snapshots = [];
            $valid = true;
            foreach ($events as $event) {
                $row = $event['row'];
                if ($event['kind'] === 'entry') {
                    $after = $balance + (int) $row->quantity_added - (int) $row->quantity_removed;
                    if ((int) $row->quantity_before !== $balance || (int) $row->quantity_after !== $after) {
                        $valid = false;
                        break;
                    }
                } else {
                    $after = $balance - (int) $row->quantity;
                    if ($after < 0 || ($row->full_before !== null && ((int) $row->full_before !== $balance || (int) $row->full_after !== $after))) {
                        $valid = false;
                        break;
                    }
                    if ($row->full_before === null) $snapshots[$row->id] = [$balance, $after];
                }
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
        // Historic snapshots remain factual even if this migration is rolled back.
    }
};
