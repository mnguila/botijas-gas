<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockDamageEvent extends Model
{
    protected $fillable = [
        'product_id', 'location_id', 'product_sale_id', 'kind', 'quantity',
        'refund_cents', 'reason', 'created_by_user_id', 'received_location_id', 'supplier_name', 'reference', 'replacement_date', 'source_damage_event_id',
        'cancelled_at', 'cancelled_by_user_id', 'cancellation_reason',
    ];

    protected $casts = ['quantity' => 'integer', 'refund_cents' => 'integer', 'cancelled_at' => 'datetime', 'replacement_date' => 'date'];

    public function product() { return $this->belongsTo(Product::class)->withTrashed(); }
    public function location() { return $this->belongsTo(Location::class); }
    public function receivedLocation() { return $this->belongsTo(Location::class, 'received_location_id'); }
    public function saleItem() { return $this->belongsTo(ProductSale::class, 'product_sale_id'); }
    public function createdBy() { return $this->belongsTo(User::class, 'created_by_user_id'); }
    public function cancelledBy() { return $this->belongsTo(User::class, 'cancelled_by_user_id'); }
    public function revisions() { return $this->hasMany(StockDamageEventRevision::class); }
    public function replacements() { return $this->hasMany(self::class, 'source_damage_event_id'); }
    public function sourceDamage() { return $this->belongsTo(self::class, 'source_damage_event_id'); }
}
