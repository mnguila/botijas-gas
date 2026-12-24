<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductSale;
use App\Models\ProductStandStock;
use App\Models\Location;
use App\Models\OperationalExpense;
use App\Models\StockDamageEvent;
use App\Services\InventoryBalances;
use App\Services\PendingStandClosures;
use App\Services\SalesMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function index(Request $request, SalesMetrics $salesMetrics, InventoryBalances $balances, PendingStandClosures $pendingStandClosures)
    {
        $month = $request->validate(['month' => ['nullable', 'date_format:Y-m']])['month'] ?? now()->format('Y-m');
        $monthStart = CarbonImmutable::parse($month.'-01', config('app.timezone'));
        $user = $request->user();
        $pendingClosures = $pendingStandClosures->forUser($user);
        $canViewDailyExpenses = $user->hasPermission('expenses.daily.view');
        $canViewMonthlyExpenses = $user->hasPermission('expenses.monthly.view');
        $today = CarbonImmutable::today(config('app.timezone'));
        $expenses = OperationalExpense::query()->where('status', 'approved');
        $canOpenExpenses = $user->hasPermission('expenses.create') || $user->hasPermission('expenses.view') || $user->hasPermission('expenses.approve');
        $dailyExpenseCents = $canViewDailyExpenses ? (int) (clone $expenses)->whereDate('expense_date', $today->toDateString())->sum('amount_cents') : 0;
        $monthlyExpenseCents = $canViewMonthlyExpenses ? (int) (clone $expenses)->whereDate('expense_date', '>=', $today->startOfMonth()->toDateString())
            ->whereDate('expense_date', '<', $today->startOfMonth()->addMonth()->toDateString())->sum('amount_cents') : 0;
        $assignedStand = $user->salesLocation?->kind === 'physical' && $user->salesLocation->is_sales_point
            ? $user->salesLocation : null;
        $assignedStandStocks = $assignedStand
            ? ProductStandStock::with('product')->where('location_id', $assignedStand->id)
                ->where(fn ($query) => $query->where('quantity', '>', 0)->orWhere('empty_quantity', '>', 0)->orWhere('damaged_quantity', '>', 0))
                ->get()->sortBy(fn (ProductStandStock $stock) => $stock->product?->label)->values()
            : collect();
        $assignedStandAvailable = $assignedStandStocks->sum(fn (ProductStandStock $stock) => max(0, $stock->available_quantity));
        $assignedStandEmpty = $assignedStandStocks->sum('empty_quantity');
        $assignedStandDamaged = $assignedStandStocks->sum('damaged_quantity');
        $canViewStandOverview = $user->salesLocation === null && collect([
            'sales.unit.create', 'sales.wholesale.create', 'sales.closings.manage',
            'sales.history.view', 'allocations.manage', 'products.manage',
        ])->contains(fn (string $permission) => $user->hasPermission($permission));
        $canViewStandRevenue = $canViewStandOverview && $user->hasPermission('dashboard.stands.sales.view');
        $standOverview = collect();
        if ($canViewStandOverview) {
            $stands = Location::where('kind', 'physical')->where('is_sales_point', true)
                ->where('is_active', true)->orderBy('name')->get();
            $today = CarbonImmutable::today(config('app.timezone'));
            $dayStart = $today->format('Y-m-d H:i:s');
            $dayEnd = $today->addDay()->format('Y-m-d H:i:s');
            $standIds = $stands->pluck('id');
            $salesToday = $canViewStandRevenue ? ProductSale::where('channel', 'unit')->whereIn('location_id', $standIds)
                ->whereNull('cancelled_at')
                ->whereHas('order', fn ($orders) => $orders->whereNull('cancelled_at'))
                ->where('sold_at', '>=', $dayStart)->where('sold_at', '<', $dayEnd)
                ->get(['location_id', 'quantity', 'unit_price'])->groupBy('location_id')
                ->map(fn ($sales) => $sales->sum(fn (ProductSale $sale) =>
                    $sale->quantity * (int) round((float) $sale->unit_price * 100))) : collect();
            $refundsToday = $canViewStandRevenue ? StockDamageEvent::where('kind', 'refund')->whereIn('location_id', $standIds)
                ->whereNull('cancelled_at')
                ->whereHas('saleItem', fn ($sales) => $sales->where('channel', 'unit')
                    ->whereHas('order', fn ($orders) => $orders->whereNull('cancelled_at')))
                ->where('created_at', '>=', $dayStart)->where('created_at', '<', $dayEnd)
                ->get(['location_id', 'refund_cents'])->groupBy('location_id')
                ->map(fn ($refunds) => $refunds->sum('refund_cents')) : collect();
            $stocksByStand = ProductStandStock::with('product')->whereIn('location_id', $stands->pluck('id'))
                ->get()->groupBy('location_id');
            $standOverview = $stands->map(function (Location $stand) use ($stocksByStand, $salesToday, $refundsToday, $canViewStandRevenue) {
                $stocks = $stocksByStand->get($stand->id, collect());
                $available = $stocks->sum(fn (ProductStandStock $stock) => max(0, $stock->available_quantity));
                $empty = $stocks->sum('empty_quantity');
                $damaged = $stocks->sum('damaged_quantity');

                return [
                    'location' => $stand,
                    'available' => $available,
                    'empty' => $empty,
                    'damaged' => $damaged,
                    'total' => $available + $empty + $damaged,
                    'daily_revenue_cents' => $canViewStandRevenue ? (int) ($salesToday->get($stand->id, 0) - $refundsToday->get($stand->id, 0)) : null,
                    'stocks' => $stocks->filter(fn (ProductStandStock $stock) => $stock->quantity > 0 || $stock->empty_quantity > 0)
                        ->sortBy(fn (ProductStandStock $stock) => $stock->product?->label)->values(),
                ];
            });
        }
        $canManageProducts = $user->hasPermission('products.manage');
        $canViewSalesHistory = $request->user()->hasPermission('sales.history.view');
        $topPurchased = $canViewSalesHistory ? $this->topPurchased($monthStart) : collect();
        $highestPurchased = $topPurchased->max('total') ?? 0;
        $canViewSalesProfit = $user->canViewSalesProfit();
        $products = $canManageProducts ? Product::orderBy('brand')->orderBy('weight_kg')->get() : collect();
        $standDamaged = $canManageProducts
            ? ProductStandStock::selectRaw('product_id, SUM(damaged_quantity) as total')->groupBy('product_id')->pluck('total', 'product_id')
            : collect();
        $rows = $products->map(function (Product $product) use ($canViewSalesProfit, $standDamaged, $balances) {
            $unitCostCents = (int) round((float) $product->purchase_price * 100);
            $canProjectProfit = $canViewSalesProfit && $product->isReadyForSale();
            $damaged = $product->damaged_quantity + (int) ($standDamaged[$product->id] ?? 0);
            $sellable = max(0, $product->quantity - $damaged - $balances->inTransitQuantity($product));

            return [
                'product' => $product,
                'available_quantity' => $sellable,
                'investment_cents' => $unitCostCents * $product->quantity,
                'damaged_quantity' => $damaged,
                'damaged_investment_cents' => $unitCostCents * $damaged,
                'sellable_quantity' => $sellable,
                'reseller_profit_cents' => $canProjectProfit
                    ? ((int) round((float) $product->reseller_price * 100) - $unitCostCents) * $sellable
                    : null,
                'unit_profit_cents' => $canProjectProfit
                    ? ((int) round((float) $product->unit_price * 100) - $unitCostCents) * $sellable
                    : null,
            ];
        })->sortByDesc('investment_cents')->values();

        $totalInvestmentCents = $rows->sum('investment_cents');
        $warehouseFull = $products->sum(fn (Product $product) => $balances->centralPhysicalQuantity($product));
        $warehouseEmpty = $products->sum(fn (Product $product) => $balances->centralEmptyQuantity($product));
        $warehouseTotal = $warehouseFull + $warehouseEmpty;
        $damagedInvestmentCents = $rows->sum('damaged_investment_cents');
        $damagedUnits = $rows->sum('damaged_quantity');
        $resellerProfitCents = $rows->sum('reseller_profit_cents');
        $unitProfitCents = $rows->sum('unit_profit_cents');
        $totalUnits = $rows->sum('available_quantity');
        $productCount = $products->count();
        $unpricedCount = $products->filter(fn (Product $product) => $product->quantity > 0 && (float) $product->purchase_price <= 0)->count();
        $topRows = $rows->filter(fn (array $row) => $row['investment_cents'] > 0)->take(6);
        $highestInvestmentCents = $topRows->max('investment_cents') ?? 0;
        $visibleSalesChannels = $canViewSalesHistory
            ? ['wholesale', 'unit']
            : array_values(array_filter([
                $user->hasPermission('sales.wholesale.create') && $user->salesLocation ? 'wholesale' : null,
                $user->hasPermission('sales.unit.create') && in_array($user->salesLocation?->kind, ['physical', 'warehouse'], true) ? 'unit' : null,
            ]));
        $salesMetrics = $visibleSalesChannels ? $salesMetrics->build($user) : null;
        $dailySalesRevenueCents = $salesMetrics === null ? null
            : collect($visibleSalesChannels)->sum(fn (string $channel) => $salesMetrics[$channel]['today_revenue_cents']);
        $dailySalesQuantity = $salesMetrics === null ? null
            : collect($visibleSalesChannels)->sum(fn (string $channel) => $salesMetrics[$channel]['today_quantity']);
        return view('dashboard.index', compact(
            'rows', 'totalInvestmentCents', 'warehouseFull', 'warehouseEmpty', 'warehouseTotal', 'damagedInvestmentCents', 'damagedUnits', 'resellerProfitCents', 'unitProfitCents', 'productCount', 'unpricedCount', 'topRows', 'highestInvestmentCents', 'salesMetrics', 'visibleSalesChannels', 'dailySalesRevenueCents', 'dailySalesQuantity', 'canManageProducts', 'canViewSalesProfit', 'canViewSalesHistory', 'canViewDailyExpenses', 'canViewMonthlyExpenses', 'canOpenExpenses', 'dailyExpenseCents', 'monthlyExpenseCents', 'month', 'topPurchased', 'highestPurchased', 'assignedStand', 'assignedStandStocks', 'assignedStandAvailable', 'assignedStandEmpty', 'assignedStandDamaged', 'canViewStandOverview', 'canViewStandRevenue', 'standOverview', 'pendingClosures', 'totalUnits'
        ));
    }

    private function topPurchased(CarbonImmutable $monthStart)
    {
        $start = $monthStart->format('Y-m-d H:i:s');
        $end = $monthStart->addMonth()->format('Y-m-d H:i:s');
        $sold = ProductSale::query()
            ->select('product_id', 'channel')->selectRaw('SUM(quantity) AS total')
            ->whereHas('order', fn ($orders) => $orders->whereNull('cancelled_at'))
            ->where('sold_at', '>=', $start)->where('sold_at', '<', $end)
            ->groupBy('product_id', 'channel')->get();
        $refunded = StockDamageEvent::query()
            ->join('product_sales', 'stock_damage_events.product_sale_id', '=', 'product_sales.id')
            ->join('sale_orders', 'product_sales.sale_order_id', '=', 'sale_orders.id')
            ->where('stock_damage_events.kind', 'refund')
            ->whereNull('sale_orders.cancelled_at')
            ->where('stock_damage_events.created_at', '>=', $start)
            ->where('stock_damage_events.created_at', '<', $end)
            ->select('stock_damage_events.product_id', 'product_sales.channel')
            ->selectRaw('SUM(stock_damage_events.quantity) AS total')
            ->groupBy('stock_damage_events.product_id', 'product_sales.channel')->get();

        $quantities = [];
        foreach ($sold as $row) {
            $quantities[$row->product_id][$row->channel] = (int) $row->total;
        }
        foreach ($refunded as $row) {
            $quantities[$row->product_id][$row->channel] = ($quantities[$row->product_id][$row->channel] ?? 0) - (int) $row->total;
        }
        $products = Product::withTrashed()->whereIn('id', array_keys($quantities))->get()->keyBy('id');

        return collect($quantities)->map(function (array $channels, int $productId) use ($products) {
            $wholesale = max(0, $channels['wholesale'] ?? 0);
            $unit = max(0, $channels['unit'] ?? 0);

            return ['product' => $products->get($productId), 'wholesale' => $wholesale, 'unit' => $unit, 'total' => $wholesale + $unit];
        })->filter(fn (array $row) => $row['product'] && $row['total'] > 0)
            ->sortByDesc('total')->take(5)->values();
    }
}
