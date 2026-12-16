<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductAllocationRevision extends Model
{
    protected $fillable = [
        'changed_by_user_id', 'old_product_id', 'new_product_id', 'old_location_id',
        'new_location_id', 'old_quantity', 'new_quantity', 'reason',
    ];

    public function changedBy() { return $this->belongsTo(User::class, 'changed_by_user_id'); }
    public function oldProduct() { return $this->belongsTo(Product::class, 'old_product_id')->withTrashed(); }
    public function newProduct() { return $this->belongsTo(Product::class, 'new_product_id')->withTrashed(); }
    public function oldLocation() { return $this->belongsTo(Location::class, 'old_location_id'); }
    public function newLocation() { return $this->belongsTo(Location::class, 'new_location_id'); }
}
