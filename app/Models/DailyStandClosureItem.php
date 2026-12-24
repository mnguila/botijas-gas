<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DailyStandClosureItem extends Model
{
    protected $fillable = [
        'product_id', 'empty_product_id', 'sent_quantity', 'sold_quantity', 'full_return_quantity', 'empty_stock_return_quantity',
        'empty_return_quantity', 'no_exchange_quantity', 'no_exchange_unit_price', 'unit_price', 'unit_cost',
        'debt_before_quantity', 'debt_after_quantity', 'digital_sold_quantity',
        'digital_no_exchange_quantity', 'digital_sales_total',
        'opening_full_quantity', 'opening_empty_quantity', 'opening_damaged_quantity',
    ];

    protected $casts = [
        'sent_quantity' => 'integer', 'sold_quantity' => 'integer',
        'full_return_quantity' => 'integer', 'empty_return_quantity' => 'integer', 'empty_stock_return_quantity' => 'integer',
        'no_exchange_quantity' => 'integer', 'debt_before_quantity' => 'integer', 'debt_after_quantity' => 'integer',
        'digital_sold_quantity' => 'integer', 'digital_no_exchange_quantity' => 'integer', 'digital_sales_total' => 'decimal:2',
        'opening_full_quantity' => 'integer', 'opening_empty_quantity' => 'integer', 'opening_damaged_quantity' => 'integer',
    ];

    public function product() { return $this->belongsTo(Product::class)->withTrashed(); }
    public function emptyProduct() { return $this->belongsTo(Product::class, 'empty_product_id')->withTrashed(); }
    public function closure() { return $this->belongsTo(DailyStandClosure::class, 'daily_stand_closure_id'); }
}
