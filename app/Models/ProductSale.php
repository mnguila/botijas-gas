<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductSale extends Model
{
    protected $fillable = ['sale_order_id', 'product_id', 'empty_product_id', 'channel', 'location_id', 'vehicle_location_id', 'quantity', 'refunded_quantity', 'unit_price', 'unit_discount', 'unit_cost', 'truck_plate', 'driver_name', 'created_by_user_id', 'note', 'sold_at', 'cancelled_at', 'cancelled_by_user_id', 'full_before', 'full_after', 'empty_before', 'empty_after', 'received_full_before', 'received_full_after', 'received_empty_before', 'received_empty_after'];

    public function emptyProduct() { return $this->belongsTo(Product::class, 'empty_product_id')->withTrashed(); }

    protected $casts = ['sold_at' => 'datetime', 'cancelled_at' => 'datetime', 'refunded_quantity' => 'integer', 'unit_discount' => 'decimal:2',
        'full_before' => 'integer', 'full_after' => 'integer', 'empty_before' => 'integer', 'empty_after' => 'integer',
        'received_full_before' => 'integer', 'received_full_after' => 'integer',
        'received_empty_before' => 'integer', 'received_empty_after' => 'integer'];

    public function damageEvents()
    {
        return $this->hasMany(StockDamageEvent::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function order()
    {
        return $this->belongsTo(SaleOrder::class, 'sale_order_id');
    }

    public function location()
    {
        return $this->belongsTo(Location::class);
    }

    public function vehicleLocation()
    {
        return $this->belongsTo(Location::class, 'vehicle_location_id');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function cancelledBy()
    {
        return $this->belongsTo(User::class, 'cancelled_by_user_id');
    }
}
