<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    protected $fillable = ['name', 'type', 'nuit', 'physical_address', 'is_active', 'wholesale_discount', 'wholesale_discount_all_products'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'wholesale_discount' => 'decimal:2', 'wholesale_discount_all_products' => 'boolean'];
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(CustomerContact::class);
    }

    public function discountProducts()
    {
        return $this->belongsToMany(Product::class, 'customer_discount_products')->withTrashed();
    }

    public function hasWholesaleDiscountFor(int $productId): bool
    {
        return $this->wholesale_discount_all_products || $this->discountProducts()->whereKey($productId)->exists();
    }
}
