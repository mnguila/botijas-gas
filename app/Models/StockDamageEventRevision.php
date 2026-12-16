<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockDamageEventRevision extends Model
{
    protected $fillable = [
        'changed_by_user_id', 'old_product_id', 'new_product_id',
        'old_quantity', 'new_quantity', 'old_reason', 'new_reason',
    ];

    public function changedBy() { return $this->belongsTo(User::class, 'changed_by_user_id'); }
    public function oldProduct() { return $this->belongsTo(Product::class, 'old_product_id')->withTrashed(); }
    public function newProduct() { return $this->belongsTo(Product::class, 'new_product_id')->withTrashed(); }
}
