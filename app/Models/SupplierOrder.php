<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupplierOrder extends Model
{
    protected $fillable = ['supplier_name', 'reference', 'status', 'note', 'created_by_user_id', 'sent_by_user_id', 'sent_at', 'received_at', 'cancelled_at', 'cancelled_by_user_id', 'cancellation_reason'];

    protected $casts = ['sent_at' => 'datetime', 'received_at' => 'datetime', 'cancelled_at' => 'datetime'];

    public function items() { return $this->hasMany(SupplierOrderItem::class); }
    public function createdBy() { return $this->belongsTo(User::class, 'created_by_user_id'); }
    public function sentBy() { return $this->belongsTo(User::class, 'sent_by_user_id'); }
    public function cancelledBy() { return $this->belongsTo(User::class, 'cancelled_by_user_id'); }
}
