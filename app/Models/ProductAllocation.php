<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductAllocation extends Model
{
    protected $fillable = ['product_id', 'location_id', 'quantity', 'allocation_date', 'created_by_user_id', 'note', 'allocation_dispatch_id', 'cancelled_at', 'cancelled_by_user_id', 'cancellation_reason'];

    protected $casts = ['allocation_date' => 'date', 'cancelled_at' => 'datetime'];

    public function revisions() { return $this->hasMany(ProductAllocationRevision::class); }
    public function cancelledBy() { return $this->belongsTo(User::class, 'cancelled_by_user_id'); }

    public function dispatch()
    {
        return $this->belongsTo(AllocationDispatch::class, 'allocation_dispatch_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function location()
    {
        return $this->belongsTo(Location::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
