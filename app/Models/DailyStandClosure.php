<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DailyStandClosure extends Model
{
    protected $fillable = [
        'location_id', 'business_date', 'sale_order_id', 'created_by_user_id',
        'paper_path', 'paper_name', 'difference_reason', 'note', 'cancelled_at', 'cancelled_by_user_id', 'cancellation_reason',
    ];

    protected $casts = ['business_date' => 'date', 'cancelled_at' => 'datetime'];

    public function items() { return $this->hasMany(DailyStandClosureItem::class); }
    public function exchanges() { return $this->hasMany(DailyStandClosureExchange::class); }
    public function location() { return $this->belongsTo(Location::class); }
    public function saleOrder() { return $this->belongsTo(SaleOrder::class); }
    public function createdBy() { return $this->belongsTo(User::class, 'created_by_user_id'); }
}
