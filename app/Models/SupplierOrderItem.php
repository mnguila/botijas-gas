<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupplierOrderItem extends Model
{
    protected $fillable = ['product_id', 'quantity', 'received_quantity'];

    protected $casts = ['quantity' => 'integer', 'received_quantity' => 'integer'];

    public function order() { return $this->belongsTo(SupplierOrder::class, 'supplier_order_id'); }
    public function product() { return $this->belongsTo(Product::class)->withTrashed(); }
    public function receipts() { return $this->hasMany(SupplierOrderReceipt::class); }
}
