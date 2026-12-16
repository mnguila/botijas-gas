<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AllocationDispatch extends Model
{
    protected $fillable = ['truck_plate', 'driver_name', 'note', 'created_by_user_id'];

    public function allocations() { return $this->hasMany(ProductAllocation::class); }
    public function createdBy() { return $this->belongsTo(User::class, 'created_by_user_id'); }
}
