<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductStandStock extends Model
{
    protected $fillable = ['product_id', 'location_id', 'quantity', 'empty_quantity', 'damaged_quantity', 'debt_quantity'];

    protected $casts = ['quantity' => 'integer', 'empty_quantity' => 'integer', 'damaged_quantity' => 'integer', 'debt_quantity' => 'integer'];

    public function getAvailableQuantityAttribute(): int
    {
        return $this->quantity - $this->damaged_quantity;
    }

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function location()
    {
        return $this->belongsTo(Location::class);
    }
}
