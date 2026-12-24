<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DailyStandClosureExchange extends Model
{
    protected $fillable = ['sold_product_id', 'returned_product_id', 'quantity'];

    protected $casts = ['quantity' => 'integer'];

    public function closure() { return $this->belongsTo(DailyStandClosure::class, 'daily_stand_closure_id'); }
    public function soldProduct() { return $this->belongsTo(Product::class, 'sold_product_id')->withTrashed(); }
    public function returnedProduct() { return $this->belongsTo(Product::class, 'returned_product_id')->withTrashed(); }
}
