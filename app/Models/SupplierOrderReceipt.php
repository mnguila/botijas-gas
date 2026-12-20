<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupplierOrderReceipt extends Model
{
    protected $fillable = ['quantity', 'created_by_user_id', 'received_at'];

    protected $casts = ['received_at' => 'datetime', 'quantity' => 'integer'];

    public function item() { return $this->belongsTo(SupplierOrderItem::class, 'supplier_order_item_id'); }
    public function createdBy() { return $this->belongsTo(User::class, 'created_by_user_id'); }
}
