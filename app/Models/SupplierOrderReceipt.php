<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupplierOrderReceipt extends Model
{
    protected $fillable = ['quantity', 'supplier_guide_reference', 'created_by_user_id', 'received_at', 'full_before', 'full_after', 'empty_before', 'empty_after'];

    protected $casts = ['received_at' => 'datetime', 'quantity' => 'integer', 'full_before' => 'integer', 'full_after' => 'integer', 'empty_before' => 'integer', 'empty_after' => 'integer'];

    public function item() { return $this->belongsTo(SupplierOrderItem::class, 'supplier_order_item_id'); }
    public function createdBy() { return $this->belongsTo(User::class, 'created_by_user_id'); }
}
