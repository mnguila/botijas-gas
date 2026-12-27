<?php

namespace App\Services;

use App\Models\ProductAllocation;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class PendingStandClosures
{
    public function forUser(User $user): Collection
    {
        if (! $user->hasPermission('sales.closings.manage')) return collect();

        $standId = ! $user->is_super_admin && $user->salesLocation?->kind === 'physical'
            ? $user->salesLocation->id : null;

        return $this->queryBefore(today()->toDateString())
            ->when($standId, fn ($query) => $query->where('product_allocations.location_id', $standId))
            ->get();
    }

    public function firstForLocationBefore(int $locationId, string $date): ?ProductAllocation
    {
        return $this->queryBefore($date)
            ->where('product_allocations.location_id', $locationId)
            ->first();
    }

    private function queryBefore(string $date): Builder
    {
        return ProductAllocation::query()
            ->select('product_allocations.location_id')
            ->selectRaw('DATE(COALESCE(product_allocations.allocation_date, product_allocations.created_at)) as business_date, SUM(product_allocations.quantity) as sent_quantity')
            ->whereNull('product_allocations.cancelled_at')
            ->whereRaw('DATE(COALESCE(product_allocations.allocation_date, product_allocations.created_at)) < ?', [$date])
            ->whereHas('location', fn ($query) => $query->where('kind', 'physical')->where('is_sales_point', true))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('daily_stand_closures')
                ->whereColumn('daily_stand_closures.location_id', 'product_allocations.location_id')
                ->whereNull('daily_stand_closures.cancelled_at')
                ->whereRaw('DATE(daily_stand_closures.business_date) = DATE(COALESCE(product_allocations.allocation_date, product_allocations.created_at))'))
            ->groupBy('product_allocations.location_id')
            ->groupByRaw('DATE(COALESCE(product_allocations.allocation_date, product_allocations.created_at))')
            ->with('location:id,name')
            ->orderBy('business_date')
            ->orderBy('product_allocations.location_id');
    }
}
