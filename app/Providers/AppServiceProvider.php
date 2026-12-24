<?php

namespace App\Providers;

use App\Models\Product;
use App\Models\ProductStandStock;
use App\Models\SupplierOrder;
use App\Services\PendingStandClosures;
use Illuminate\Support\Facades\View;
use Illuminate\View\View as BladeView;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        View::composer('layouts.app', function (BladeView $view): void {
            $canViewDamageNotifications = auth()->user()?->hasPermission('damages.central.manage') ?? false;
            $pendingDamageProducts = $canViewDamageNotifications
                ? Product::where('damaged_quantity', '>', 0)->orderBy('brand')->orderBy('weight_kg')
                    ->get(['id', 'brand', 'weight_kg', 'damaged_quantity'])
                : collect();
            $canViewDebtNotifications = auth()->user()?->hasPermission('sales.closings.manage') ?? false;
            $pendingClosures = $canViewDebtNotifications
                ? app(PendingStandClosures::class)->forUser(auth()->user()) : collect();
            $pendingClosureTotal = $pendingClosures->count();
            $canViewSupplierOrderNotifications = auth()->user()?->hasPermission('supplier-orders.request')
                || auth()->user()?->hasPermission('supplier-orders.warehouse');
            $pendingSupplierOrders = $canViewSupplierOrderNotifications
                ? SupplierOrder::with('items')->whereIn('status', ['draft', 'sent', 'partial'])->orderBy('created_at')->get()
                : collect();
            $pendingStandDebts = collect();
            if ($canViewDebtNotifications) {
                $query = ProductStandStock::with(['product', 'location'])->where('debt_quantity', '>', 0);
                if (! auth()->user()->is_super_admin && auth()->user()->sales_location_id) {
                    $query->where('location_id', auth()->user()->sales_location_id);
                }
                $pendingStandDebts = $query->orderBy('location_id')->orderBy('product_id')->get();
            }
            $damageTotal = $pendingDamageProducts->sum('damaged_quantity');
            $debtTotal = $pendingStandDebts->sum('debt_quantity');
            $supplierOrderTotal = $pendingSupplierOrders->count();
            $notificationParts = [];
            if ($damageTotal > 0) $notificationParts[] = $damageTotal.' '.($damageTotal === 1 ? 'botija avariada aguarda' : 'botijas avariadas aguardam').' reposição';
            if ($debtTotal > 0) $notificationParts[] = $debtTotal.' '.($debtTotal === 1 ? 'botija em dívida na banca' : 'botijas em dívida nas bancas');
            if ($pendingClosureTotal > 0) $notificationParts[] = $pendingClosureTotal.' '.($pendingClosureTotal === 1 ? 'fecho diário pendente' : 'fechos diários pendentes');
            if ($supplierOrderTotal > 0) $notificationParts[] = $supplierOrderTotal.' '.($supplierOrderTotal === 1 ? 'encomenda pendente' : 'encomendas pendentes');

            $view->with([
                'canViewDamageNotifications' => $canViewDamageNotifications,
                'canViewDebtNotifications' => $canViewDebtNotifications,
                'canViewSupplierOrderNotifications' => $canViewSupplierOrderNotifications,
                'pendingSupplierOrders' => $pendingSupplierOrders,
                'pendingSupplierOrderTotal' => $supplierOrderTotal,
                'pendingDamageProducts' => $pendingDamageProducts,
                'pendingDamageTotal' => $damageTotal,
                'pendingStandDebts' => $pendingStandDebts,
                'pendingStandDebtTotal' => $debtTotal,
                'pendingClosures' => $pendingClosures,
                'pendingClosureTotal' => $pendingClosureTotal,
                'notificationTotal' => $damageTotal + $debtTotal + $pendingClosureTotal + $supplierOrderTotal,
                'notificationLabel' => 'Notificações'.($notificationParts ? ': '.implode(' · ', $notificationParts) : ''),
            ]);
        });
    }
}
