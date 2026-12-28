<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\DailyStandClosure;
use App\Models\Location;
use App\Models\OperationalExpense;
use App\Models\Product;
use App\Models\ProductAllocation;
use App\Models\ProductSale;
use App\Models\ProductStandStock;
use App\Models\StockDamageEvent;
use App\Models\SaleOrder;
use App\Models\User;
use App\Services\InventoryBalances;
use App\Services\EmptyCylinderInventory;
use App\Services\DeliveryGuidePdf;
use App\Services\SalesHistoryPdf;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SalesController extends Controller
{
    public function index(InventoryBalances $balances)
    {
        $pageChannel = match (request()->route()->getName()) {
            'sales.unit.index' => 'unit',
            'sales.wholesale.index' => 'wholesale',
            default => null,
        };
        $assignedPoint = auth()->user()->is_super_admin ? null : auth()->user()->salesLocation;
        $canWholesale = $pageChannel !== 'unit' && auth()->user()->hasPermission('sales.wholesale.create');
        $canUnit = $pageChannel !== 'wholesale' && auth()->user()->hasPermission('sales.unit.create')
            && ($assignedPoint === null || in_array($assignedPoint->kind, ['physical', 'warehouse'], true));
        $products = Product::orderBy('brand')->orderBy('weight_kg')->get();
        $sellableProducts = $products->filter(fn (Product $product) => $product->isReadyForSale())->values();
        $customers = Customer::with('discountProducts')->where('is_active', true)->orderBy('name')->get(['id', 'name', 'nuit', 'wholesale_discount', 'wholesale_discount_all_products']);
        $stands = Location::where('is_sales_point', true)->whereIn('kind', ['physical', 'warehouse'])->where('is_active', true)->orderBy('kind')->orderBy('name')->get();
        if ($assignedPoint) $stands = $stands->where('id', $assignedPoint->id)->values();
        $warehouses = Location::where('is_sales_point', true)->where('kind', 'warehouse')->where('is_active', true)->orderBy('name')->get();
        $centralStock = $products->mapWithKeys(fn (Product $product) => [$product->id => $balances->centralQuantity($product)]);
        $standStock = ProductStandStock::whereIn('location_id', $stands->pluck('id'))
            ->whereIn('product_id', $products->pluck('id'))
            ->get(['location_id', 'product_id', 'quantity', 'damaged_quantity'])
            ->groupBy('location_id')
            ->map(fn ($rows) => $rows->mapWithKeys(fn ($row) => [$row->product_id => $row->available_quantity]));
        $orders = $this->groupSalesQuery(auth()->user())
            ->with(['items.product', 'items.damageEvents', 'dailyClosure', 'customer', 'location', 'createdBy'])
            ->when($pageChannel, fn ($query) => $query->where('channel', $pageChannel))
            ->latest('id')->paginate(50);
        $orderDates = $orders->pluck('sold_at')->filter()->map(fn ($date) => $date->toDateString())->unique();
        $confirmedClosures = DailyStandClosure::whereIn('location_id', $orders->pluck('location_id')->filter()->unique())
            ->where(function (Builder $query) use ($orderDates) {
                foreach ($orderDates as $date) $query->orWhereDate('business_date', $date);
            })
            ->whereNull('cancelled_at')->get()->mapWithKeys(fn (DailyStandClosure $closure) => [
                $closure->location_id.'|'.$closure->business_date->toDateString() => $closure,
            ]);
        return view('sales.index', compact('products', 'sellableProducts', 'customers', 'stands', 'warehouses', 'centralStock', 'standStock', 'orders', 'confirmedClosures', 'assignedPoint', 'canWholesale', 'canUnit', 'pageChannel'));
    }

    public function history(Request $request)
    {
        $period = $this->historyPeriod($request);
        $point = $this->historyLocation($request);
        $query = $this->historyQuery($period, $point?->id);
        $cautionQuery = $this->cautionSalesQuery($period, $point?->id);

        return view('sales.history', [
            'orders' => (clone $query)->with(['items.product', 'customer', 'location', 'createdBy'])
                ->orderByDesc('sold_at')->orderByDesc('id')->paginate(50)->withQueryString(),
            'summary' => $this->historySummary($query, $period, $point?->id),
            'refunds' => $this->historyRefunds($period, $point?->id)
                ->with(['saleItem.product', 'saleItem.order', 'location', 'createdBy'])
                ->orderByDesc('created_at')->orderByDesc('id')->paginate(30, ['*'], 'refund_page')->withQueryString(),
            'expenseSummary' => $this->historyExpenseSummary($period),
            'pointDaily' => $this->historyPointDaily($period['date'], $point?->id),
            'stockByProduct' => $this->historyStockByProduct($period['date']),
            'cautionSales' => (clone $cautionQuery)->with(['product', 'order.customer', 'order.location', 'createdBy'])
                ->orderByDesc('sold_at')->orderByDesc('id')->paginate(50, ['*'], 'caution_page')->withQueryString(),
            'cautionSummary' => $this->cautionSalesSummary($cautionQuery),
            'previousSummary' => $this->historyPreviousSummary($period, $point?->id),
            'points' => Location::whereIn('kind', ['physical', 'warehouse'])->where('is_sales_point', true)->orderBy('name')->get(),
            'selectedPoint' => $point,
            'period' => $period,
            'canViewSalesProfit' => $request->user()->canViewSalesProfit(),
        ]);
    }

    public function historyPdf(Request $request, SalesHistoryPdf $pdf)
    {
        $period = $this->historyPeriod($request);
        $point = $this->historyLocation($request);
        $query = $this->historyQuery($period, $point?->id);
        $orders = (clone $query)->with(['items.product', 'customer', 'location', 'createdBy'])
            ->orderBy('sold_at')->orderBy('id')->get();
        $filename = 'historico-vendas-'.$period['key'].'-'.$period['date'].($point ? '-posto-'.$point->id : '').'.pdf';

        $refunds = $this->historyRefunds($period, $point?->id)
            ->with(['saleItem.product', 'saleItem.order', 'location'])->orderBy('created_at')->orderBy('id')->get();
        return response($pdf->render($orders, $period['label'].($point ? ' · '.$point->name : ''), $this->historySummary($query, $period, $point?->id), $this->historyExpenseSummary($period), $request->user()->canViewSalesProfit(), $this->historyPointDaily($period['date'], $point?->id), $refunds), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function historyLocation(Request $request): ?Location
    {
        $data = $request->validate(['location_id' => ['nullable', 'integer', Rule::exists('locations', 'id')->whereIn('kind', ['physical', 'warehouse'])->where('is_sales_point', true)]]);

        return isset($data['location_id']) ? Location::findOrFail($data['location_id']) : null;
    }

    private function historyPeriod(Request $request): array
    {
        $data = $request->validate([
            'period' => ['nullable', Rule::in(['all', 'day', 'week', 'month'])],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $key = $data['period'] ?? 'all';
        $date = $data['date'] ?? CarbonImmutable::today(config('app.timezone'))->format('Y-m-d');
        $reference = CarbonImmutable::parse($date, config('app.timezone'))->startOfDay();
        [$start, $end, $label] = match ($key) {
            'day' => [$reference, $reference->addDay(), 'Dia '.$reference->format('d/m/Y')],
            'week' => [
                $reference->startOfWeek(CarbonInterface::MONDAY), $reference->startOfWeek(CarbonInterface::MONDAY)->addWeek(),
                'Semana de '.$reference->startOfWeek(CarbonInterface::MONDAY)->format('d/m/Y').' a '.$reference->endOfWeek(CarbonInterface::SUNDAY)->format('d/m/Y'),
            ],
            'month' => [
                $reference->startOfMonth(), $reference->startOfMonth()->addMonth(),
                'Mês de '.$reference->format('m/Y'),
            ],
            default => [null, null, 'Todas as datas'],
        };

        return compact('key', 'date', 'start', 'end', 'label');
    }

    private function historyQuery(array $period, ?int $locationId = null): Builder
    {
        $query = SaleOrder::query()->whereNull('cancelled_at');
        if ($locationId !== null) $query->where('channel', 'unit')->where('location_id', $locationId);
        if ($period['start']) {
            $query->where('sold_at', '>=', $period['start']->format('Y-m-d H:i:s'))
                ->where('sold_at', '<', $period['end']->format('Y-m-d H:i:s'));
        }

        return $query;
    }

    private function cautionSalesQuery(array $period, ?int $locationId): Builder
    {
        return ProductSale::query()->where('channel', 'unit')->whereNull('empty_product_id')
            ->whereNull('cancelled_at')
            ->whereHas('order', fn ($orders) => $orders->whereNull('cancelled_at'))
            ->when($locationId !== null, fn ($query) => $query->where('location_id', $locationId))
            ->when($period['start'], fn ($query) => $query
                ->where('sold_at', '>=', $period['start']->format('Y-m-d H:i:s'))
                ->where('sold_at', '<', $period['end']->format('Y-m-d H:i:s')));
    }

    private function cautionSalesSummary(Builder $query): array
    {
        $summary = ['sales' => 0, 'quantity' => 0, 'refunded' => 0, 'amount_cents' => 0];
        (clone $query)->chunkById(500, function ($sales) use (&$summary) {
            foreach ($sales as $sale) {
                $summary['sales']++;
                $summary['quantity'] += $sale->quantity;
                $summary['refunded'] += $sale->refunded_quantity;
                $summary['amount_cents'] += ($sale->quantity - $sale->refunded_quantity)
                    * (int) round((float) $sale->unit_price * 100);
            }
        });

        return $summary;
    }

    private function historyStockByProduct(string $date)
    {
        $rows = [];
        ProductSale::with('product')->whereDate('sold_at', $date)->whereNull('cancelled_at')
            ->whereHas('order', fn ($orders) => $orders->whereNull('cancelled_at'))
            ->chunkById(500, function ($sales) use (&$rows) {
                foreach ($sales as $sale) {
                    if (! isset($rows[$sale->product_id])) {
                        $rows[$sale->product_id] = [
                            'label' => $sale->product?->label ?? 'Produto removido',
                            'quantity' => 0,
                            'full_before' => $sale->full_before,
                            'empty_before' => $sale->empty_before,
                            'full_after' => null,
                            'empty_after' => null,
                        ];
                    }
                    $rows[$sale->product_id]['quantity'] += $sale->quantity;
                    $rows[$sale->product_id]['full_after'] = $sale->full_after;
                    $rows[$sale->product_id]['empty_after'] = $sale->empty_after;
                }
            });

        return collect($rows)->sortBy('label')->values();
    }

    private function historyPreviousSummary(array $period, ?int $locationId): ?array
    {
        if ($period['start'] === null) return null;
        $previousStart = match ($period['key']) {
            'day' => $period['start']->subDay(),
            'week' => $period['start']->subWeek(),
            'month' => $period['start']->subMonth(),
        };
        $previous = $period;
        $previous['start'] = $previousStart;
        $previous['end'] = $period['start'];

        return ['label' => match ($period['key']) {
            'day' => 'dia anterior', 'week' => 'semana anterior', 'month' => 'mês anterior',
        }, 'summary' => $this->historySummary($this->historyQuery($previous, $locationId), $previous, $locationId)];
    }

    private function historyRefunds(array $period, ?int $locationId = null): Builder
    {
        $query = StockDamageEvent::query()->where('kind', 'refund')
            ->whereHas('saleItem.order', fn ($orders) => $orders->whereNull('cancelled_at'));
        if ($locationId !== null) $query->where('location_id', $locationId);
        if ($period['start']) {
            $query->where('created_at', '>=', $period['start']->format('Y-m-d H:i:s'))
                ->where('created_at', '<', $period['end']->format('Y-m-d H:i:s'));
        }

        return $query;
    }

    private function historyExpenseSummary(array $period): array
    {
        $query = OperationalExpense::where('status', 'approved');
        if ($period['start']) {
            $query->whereDate('expense_date', '>=', $period['start']->toDateString())
                ->whereDate('expense_date', '<', $period['end']->toDateString());
        }

        $total = $query->selectRaw('COUNT(*) as expense_count, COALESCE(SUM(amount_cents), 0) as expense_cents')->first();

        return ['count' => (int) $total->expense_count, 'amount_cents' => (int) $total->expense_cents];
    }

    private function historyPointDaily(string $date, ?int $locationId = null): array
    {
        $reference = CarbonImmutable::parse($date, config('app.timezone'))->startOfDay();
        $rows = [];
        $points = Location::whereIn('kind', ['physical', 'warehouse'])->where('is_sales_point', true)->orderBy('name');
        if ($locationId !== null) $points->whereKey($locationId);
        foreach ($points->get() as $point) {
            $rows[$point->id] = [
                'location' => $point, 'orders' => 0, 'quantity' => 0,
                'revenue_cents' => 0, 'margin_cents' => 0, 'products' => [],
            ];
        }

        SaleOrder::where('channel', 'unit')->whereNull('cancelled_at')
            ->whereIn('location_id', array_keys($rows))
            ->where('sold_at', '>=', $reference->format('Y-m-d H:i:s'))
            ->where('sold_at', '<', $reference->addDay()->format('Y-m-d H:i:s'))
            ->with('items.product')
            ->chunkById(500, function ($orders) use (&$rows) {
                foreach ($orders as $order) {
                    if (! isset($rows[$order->location_id])) continue;
                    $rows[$order->location_id]['orders']++;
                    foreach ($order->items as $item) {
                        $priceCents = (int) round((float) $item->unit_price * 100);
                        $costCents = (int) round((float) $item->unit_cost * 100);
                        $rows[$order->location_id]['quantity'] += $item->quantity;
                        $rows[$order->location_id]['revenue_cents'] += $item->quantity * $priceCents;
                        $rows[$order->location_id]['margin_cents'] += $item->quantity * ($priceCents - $costCents);
                        $product = &$rows[$order->location_id]['products'][$item->product_id];
                        if (! isset($product)) $product = [
                            'label' => $item->product?->label ?? 'Produto removido',
                            'quantity' => 0, 'revenue_cents' => 0, 'margin_cents' => 0, 'stock' => 0,
                        ];
                        $product['quantity'] += $item->quantity;
                        $product['revenue_cents'] += $item->quantity * $priceCents;
                        $product['margin_cents'] += $item->quantity * ($priceCents - $costCents);
                        unset($product);
                    }
                }
            });

        $refundPeriod = [
            'start' => $reference, 'end' => $reference->addDay(),
        ];
        $this->historyRefunds($refundPeriod)->whereIn('location_id', array_keys($rows))
            ->with(['saleItem.product'])->chunkById(500, function ($events) use (&$rows) {
                foreach ($events as $event) {
                    if (! isset($rows[$event->location_id])) continue;
                    $item = $event->saleItem;
                    $costCents = (int) round((float) $item->unit_cost * 100);
                    $marginCents = $event->refund_cents - $event->quantity * $costCents;
                    $row = &$rows[$event->location_id];
                    $row['quantity'] -= $event->quantity;
                    $row['revenue_cents'] -= $event->refund_cents;
                    $row['margin_cents'] -= $marginCents;
                    $product = &$row['products'][$item->product_id];
                    if (! isset($product)) $product = [
                        'label' => $item->product?->label ?? 'Produto removido',
                        'quantity' => 0, 'revenue_cents' => 0, 'margin_cents' => 0, 'stock' => 0,
                    ];
                    $product['quantity'] -= $event->quantity;
                    $product['revenue_cents'] -= $event->refund_cents;
                    $product['margin_cents'] -= $marginCents;
                    unset($product, $row);
                }
            });

        $stocks = ProductStandStock::whereIn('location_id', array_keys($rows))->with('product')->get();
        foreach ($stocks as $stock) {
            if (! $stock->product) continue;
            $product = &$rows[$stock->location_id]['products'][$stock->product_id];
            if (! isset($product)) $product = [
                'label' => $stock->product->label,
                'quantity' => 0, 'revenue_cents' => 0, 'margin_cents' => 0, 'stock' => 0,
            ];
            $product['stock'] = $stock->available_quantity;
            unset($product);
        }
        $warehouseId = collect($rows)->first(fn ($row) => $row['location']->kind === 'warehouse')['location']->id ?? null;
        if ($warehouseId !== null) {
            $balances = app(InventoryBalances::class);
            foreach (Product::all() as $productModel) {
                $product = &$rows[$warehouseId]['products'][$productModel->id];
                if (! isset($product)) $product = [
                    'label' => $productModel->label,
                    'quantity' => 0, 'revenue_cents' => 0, 'margin_cents' => 0, 'stock' => 0,
                ];
                $product['stock'] = $balances->centralQuantity($productModel);
                unset($product);
            }
        }
        foreach ($rows as &$row) {
            uasort($row['products'], fn ($a, $b) => strcmp($a['label'], $b['label']));
            $row['products'] = array_values($row['products']);
        }
        unset($row);

        return [
            'label' => $reference->format('d/m/Y'),
            'rows' => array_values($rows),
            'totals' => [
                'orders' => array_sum(array_column($rows, 'orders')),
                'quantity' => array_sum(array_column($rows, 'quantity')),
                'revenue_cents' => array_sum(array_column($rows, 'revenue_cents')),
                'margin_cents' => array_sum(array_column($rows, 'margin_cents')),
            ],
        ];
    }

    private function historySummary(Builder $query, array $period, ?int $locationId): array
    {
        $summary = [
            'wholesale' => ['orders' => 0, 'quantity' => 0, 'revenue_cents' => 0, 'margin_cents' => 0, 'refunds' => 0, 'refund_quantity' => 0, 'refund_cents' => 0],
            'unit' => ['orders' => 0, 'quantity' => 0, 'revenue_cents' => 0, 'margin_cents' => 0, 'refunds' => 0, 'refund_quantity' => 0, 'refund_cents' => 0],
        ];
        (clone $query)->with('items:id,sale_order_id,quantity,unit_price,unit_cost')
            ->chunkById(500, function ($orders) use (&$summary) {
                foreach ($orders as $order) {
                    $summary[$order->channel]['orders']++;
                    foreach ($order->items as $item) {
                        $summary[$order->channel]['quantity'] += $item->quantity;
                        $priceCents = (int) round((float) $item->unit_price * 100);
                        $costCents = (int) round((float) $item->unit_cost * 100);
                        $summary[$order->channel]['revenue_cents'] += $item->quantity * $priceCents;
                        $summary[$order->channel]['margin_cents'] += $item->quantity * ($priceCents - $costCents);
                    }
                }
            }, 'id');

        $this->historyRefunds($period, $locationId)->with('saleItem')->chunkById(500, function ($events) use (&$summary) {
            foreach ($events as $event) {
                $item = $event->saleItem;
                $channel = $item->channel;
                $costCents = (int) round((float) $item->unit_cost * 100);
                $summary[$channel]['quantity'] -= $event->quantity;
                $summary[$channel]['revenue_cents'] -= $event->refund_cents;
                $summary[$channel]['margin_cents'] -= $event->refund_cents - $event->quantity * $costCents;
                $summary[$channel]['refunds']++;
                $summary[$channel]['refund_quantity'] += $event->quantity;
                $summary[$channel]['refund_cents'] += $event->refund_cents;
            }
        });

        return $summary;
    }

    public function wholesale(Request $request, InventoryBalances $balances, EmptyCylinderInventory $emptyInventory)
    {
        $this->normalizeLegacyItems($request);
        $plate = $request->input('truck_plate');
        $driver = $request->input('driver_name');
        $request->merge([
            'truck_plate' => is_string($plate) ? mb_strtoupper(trim($plate)) : $plate,
            'driver_name' => is_string($driver) ? trim($driver) : $driver,
        ]);
        $data = $request->validate([
            'sale_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'truck_plate' => ['required', 'string', 'max:30'],
            'driver_name' => ['required', 'string', 'max:100'],
            'location_id' => ['nullable', 'integer', Rule::exists('locations', 'id')->where('kind', 'warehouse')->where('is_sales_point', true)->where('is_active', true)],
            'customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where('is_active', true)],
            'note' => ['nullable', 'string', 'max:255'],
            'generate_delivery_guide' => ['sometimes', 'boolean', Rule::prohibitedIf(! $request->user()->hasPermission('documents.print'))],
        ]);
        $assignedPoint = $request->user()->is_super_admin ? null : $request->user()->salesLocation;
        if (! $request->user()->is_super_admin && ! $assignedPoint && empty($data['location_id'])) {
            throw ValidationException::withMessages(['location_id' => 'Selecione o armazém de origem da venda a grosso.']);
        }
        $assignedVehicle = $assignedPoint?->kind === 'vehicle' ? $assignedPoint : null;
        $originLocationId = $assignedPoint
            ? ($assignedPoint->kind === 'warehouse' ? $assignedPoint->id : null)
            : ($data['location_id'] ?? null);
        if ($assignedVehicle?->plate && $data['truck_plate'] !== mb_strtoupper($assignedVehicle->plate)) {
            throw ValidationException::withMessages(['truck_plate' => 'A matrícula deve ser a do carro atribuído ao utilizador.']);
        }

        $order = DB::transaction(function () use ($data, $request, $balances, $emptyInventory, $assignedVehicle, $originLocationId) {
            $customer = isset($data['customer_id'])
                ? Customer::whereKey($data['customer_id'])->where('is_active', true)->lockForUpdate()->firstOrFail()
                : null;
            $discountCents = (int) round((float) ($customer?->wholesale_discount ?? 0) * 100);
            $eligibleProductIds = $customer && ! $customer->wholesale_discount_all_products
                ? $customer->discountProducts()->pluck('products.id')->map(fn ($id) => (int) $id)->all() : null;
            $order = SaleOrder::create([
                'channel' => 'wholesale', 'customer_id' => $data['customer_id'] ?? null,
                'location_id' => $originLocationId,
                'vehicle_location_id' => $assignedVehicle?->id,
                'truck_plate' => $data['truck_plate'], 'driver_name' => $data['driver_name'],
                'created_by_user_id' => $request->user()->id, 'note' => $data['note'] ?? null,
                'sold_at' => CarbonImmutable::parse($data['sale_date'] ?? today()->toDateString())->setTimeFrom(now()),
            ]);

            foreach ($data['items'] as $index => $item) {
                $product = $balances->lockProduct((int) $item['product_id']);
                if (! $product->isReadyForSale()) {
                    throw ValidationException::withMessages(["items.{$index}.product_id" => "Defina o custo do fornecedor e os preços de revendedor e por unidade de {$product->label} antes da venda."]);
                }
                $resellerPriceCents = (int) round((float) $product->reseller_price * 100);
                $itemDiscountCents = $eligibleProductIds === null || in_array($product->id, $eligibleProductIds, true) ? $discountCents : 0;
                if ($itemDiscountCents > $resellerPriceCents) {
                    throw ValidationException::withMessages(["items.{$index}.product_id" => "O desconto de {$customer->name} excede o preço de revendedor de {$product->label}."]);
                }
                $available = $balances->centralQuantity($product);
                if ($available < $item['quantity']) {
                    throw ValidationException::withMessages(["items.{$index}.quantity" => "Estoque central insuficiente para {$product->label}. Disponível: {$available}."]);
                }

                $fullBefore = $product->quantity;
                $emptyBefore = $product->empty_quantity;
                $product->decrement('quantity', (int) $item['quantity']);
                $emptyProduct = $emptyInventory->receive($product, (int) $item['quantity']);
                ProductSale::create([
                    'sale_order_id' => $order->id, 'product_id' => $product->id,
                    'empty_product_id' => $emptyProduct?->id,
                    'channel' => 'wholesale', 'location_id' => $order->location_id,
                    'vehicle_location_id' => $assignedVehicle?->id,
                    'quantity' => (int) $item['quantity'], 'unit_price' => ($resellerPriceCents - $itemDiscountCents) / 100,
                    'unit_discount' => $itemDiscountCents / 100,
                    'unit_cost' => $product->purchase_price, 'truck_plate' => $data['truck_plate'],
                    'driver_name' => $data['driver_name'], 'created_by_user_id' => $request->user()->id,
                    'note' => $data['note'] ?? null, 'sold_at' => $order->sold_at,
                    'full_before' => $fullBefore, 'full_after' => $fullBefore - (int) $item['quantity'],
                    'empty_before' => $emptyBefore, 'empty_after' => $emptyBefore + (int) $item['quantity'],
                ]);
            }

            return $order;
        });

        if ($request->boolean('generate_delivery_guide')) {
            return redirect()->route('sales.delivery-guide', $order->items()->firstOrFail());
        }

        return back()->with('success', 'Carregamento registado como venda a grosso.');
    }

    public function unit(Request $request, InventoryBalances $balances, EmptyCylinderInventory $emptyInventory)
    {
        $this->normalizeLegacyItems($request);
        $data = $request->validate([
            'sale_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'items.*.sale_mode' => ['nullable', Rule::in(['exchange', 'no_exchange'])],
            'location_id' => ['required', 'integer', 'exists:locations,id'],
            'customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where('is_active', true)],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $assignedPoint = $request->user()->is_super_admin ? null : $request->user()->salesLocation;
        abort_if($assignedPoint && ($assignedPoint->id !== (int) $data['location_id']
            || ! in_array($assignedPoint->kind, ['physical', 'warehouse'], true)), 403);

        DB::transaction(function () use ($data, $request, $balances, $emptyInventory) {
            $stand = Location::whereKey($data['location_id'])->where('is_sales_point', true)
                ->whereIn('kind', ['physical', 'warehouse'])->where('is_active', true)->lockForUpdate()->first();
            if (! $stand) throw ValidationException::withMessages(['location_id' => 'Escolha uma banca ou o armazém central.']);
            $isWarehouse = $stand->kind === 'warehouse';
            $saleDate = $data['sale_date'] ?? today()->toDateString();
            if (! $isWarehouse && DailyStandClosure::where('location_id', $stand->id)->whereDate('business_date', '>=', $saleDate)->whereNull('cancelled_at')->exists()) {
                throw ValidationException::withMessages(['sale_date' => 'Esta banca já tem um fecho neste dia ou num dia posterior. Corrija os fechos antes de registar a venda.']);
            }
            if (! $isWarehouse && $saleDate !== today()->toDateString()) {
                if (ProductAllocation::where('location_id', $stand->id)->whereNull('cancelled_at')
                    ->whereRaw('DATE(COALESCE(allocation_date, created_at)) > ?', [$saleDate])->exists()) {
                    throw ValidationException::withMessages(['sale_date' => 'Já existem distribuições posteriores nesta banca. Registe as vendas por ordem de data.']);
                }
                if (ProductSale::where('channel', 'unit')->where('location_id', $stand->id)->whereNull('cancelled_at')
                    ->whereDate('sold_at', '>', $saleDate)->exists()) {
                    throw ValidationException::withMessages(['sale_date' => 'Já existem vendas posteriores nesta banca. Registe as vendas por ordem de data.']);
                }
            }
            $order = SaleOrder::create([
                'channel' => 'unit', 'customer_id' => $data['customer_id'] ?? null,
                'location_id' => $stand->id,
                'created_by_user_id' => $request->user()->id,
                'note' => $data['note'] ?? null,
                'sold_at' => CarbonImmutable::parse($saleDate)->setTimeFrom(now()),
            ]);

            foreach ($data['items'] as $index => $item) {
                $product = $balances->lockProduct((int) $item['product_id']);
                if (! $product->isReadyForSale()) {
                    throw ValidationException::withMessages(["items.{$index}.product_id" => "Defina o custo do fornecedor e os preços de revendedor e por unidade de {$product->label} antes da venda."]);
                }
                $standBalance = $isWarehouse ? null : ProductStandStock::where('product_id', $product->id)
                    ->where('location_id', $stand->id)->first();
                $available = $isWarehouse ? $balances->centralQuantity($product) : ($standBalance?->available_quantity ?? 0);
                if ($available < $item['quantity']) {
                    throw ValidationException::withMessages(["items.{$index}.quantity" => "Estoque insuficiente de {$product->label} no local escolhido."]);
                }

                $noExchange = ($item['sale_mode'] ?? 'exchange') === 'no_exchange';
                if ($noExchange && (float) $product->unit_no_exchange_price <= 0) {
                    throw ValidationException::withMessages(["items.{$index}.sale_mode" => "Defina o preço da venda de botija com gás de {$product->label} antes de vender sem receber uma botija vazia."]);
                }

                $fullBefore = $product->quantity;
                $emptyBefore = $product->empty_quantity;
                if ($standBalance) $standBalance->decrement('quantity', (int) $item['quantity']);
                $product->decrement('quantity', (int) $item['quantity']);
                $emptyProduct = $noExchange ? null : $emptyInventory->receive($product, (int) $item['quantity'], $isWarehouse ? null : $stand->id);
                ProductSale::create([
                    'sale_order_id' => $order->id, 'product_id' => $product->id,
                    'empty_product_id' => $emptyProduct?->id,
                    'channel' => 'unit', 'location_id' => $stand->id,
                    'quantity' => (int) $item['quantity'], 'unit_price' => $noExchange ? $product->unit_no_exchange_price : $product->unit_price,
                    'unit_cost' => $product->purchase_price, 'created_by_user_id' => $request->user()->id,
                    'note' => $noExchange ? trim('Sem troca · '.($data['note'] ?? ''), ' ·') : ($data['note'] ?? null),
                    'sold_at' => $order->sold_at,
                    'full_before' => $fullBefore, 'full_after' => $fullBefore - (int) $item['quantity'],
                    'empty_before' => $emptyBefore, 'empty_after' => $emptyBefore + ($noExchange ? 0 : (int) $item['quantity']),
                ]);
            }
        });

        return back()->with('success', 'Venda por unidade registada.');
    }

    public function returnDamaged(Request $request, ProductSale $sale, InventoryBalances $balances, EmptyCylinderInventory $emptyInventory)
    {
        $this->authorizeSalePoint($request, $sale->order);
        abort_if($sale->order->dailyClosure, 409, 'As vendas do fecho diário são corrigidas no próprio fecho.');
        $this->assertUnitSaleNotClosed($sale->order);
        $reason = $request->input('reason');
        if (is_string($reason)) $request->merge(['reason' => trim($reason)]);
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        [$exchanged, $refunded, $refundCents] = DB::transaction(function () use ($request, $sale, $balances, $emptyInventory, $data) {
            $order = SaleOrder::whereKey($sale->sale_order_id)->lockForUpdate()->firstOrFail();
            abort_if($order->cancelled_at, 409, 'Esta venda foi cancelada.');
            $unitLocation = null;
            if ($order->channel === 'unit') {
                $unitLocation = Location::whereKey($order->location_id)->lockForUpdate()->firstOrFail();
                $this->assertUnitSaleNotClosed($order);
            }
            $isWarehouseUnit = $unitLocation?->kind === 'warehouse';
            $item = ProductSale::whereKey($sale->id)->lockForUpdate()->firstOrFail();
            if ($data['quantity'] > $item->quantity - $item->refunded_quantity) {
                throw ValidationException::withMessages(['quantity' => 'A quantidade excede as botijas ainda não reembolsadas deste item.']);
            }
            $product = $balances->lockProduct($item->product_id, true);
            $stand = null;
            if ($order->channel === 'unit' && ! $isWarehouseUnit) {
                $stand = ProductStandStock::firstOrCreate(
                    ['product_id' => $product->id, 'location_id' => $order->location_id], ['quantity' => 0, 'damaged_quantity' => 0]
                );
                $available = $stand->available_quantity;
            } else {
                $available = $balances->centralQuantity($product);
            }
            $exchanged = ! $product->trashed() && $product->isReadyForSale()
                ? min($available, (int) $data['quantity']) : 0;
            $refunded = (int) $data['quantity'] - $exchanged;
            $refundCents = $refunded * (int) round((float) $item->unit_price * 100);

            if ($refunded > 0) {
                if ($item->empty_product_id) {
                    $emptyInventory->reverse($item->empty_product_id, $refunded, $order->channel === 'unit' && ! $isWarehouseUnit ? $order->location_id : null);
                }
                if ($product->quantity > 1000000000 - $refunded) {
                    throw ValidationException::withMessages(['quantity' => 'O saldo ultrapassaria o limite permitido.']);
                }
                $product->increment('quantity', $refunded);
                $item->increment('refunded_quantity', $refunded);
            }
            if ($stand && $exchanged > 0) $stand->decrement('quantity', $exchanged);
            $product->increment('damaged_quantity', (int) $data['quantity']);

            foreach (['exchange' => $exchanged, 'refund' => $refunded] as $kind => $quantity) {
                if ($quantity === 0) continue;
                StockDamageEvent::create([
                    'product_id' => $product->id,
                    'location_id' => $order->channel === 'unit' ? $order->location_id : null,
                    'product_sale_id' => $item->id,
                    'kind' => $kind, 'quantity' => $quantity,
                    'refund_cents' => $kind === 'refund' ? $refundCents : 0,
                    'reason' => $data['reason'], 'created_by_user_id' => $request->user()->id,
                ]);
            }

            return [$exchanged, $refunded, $refundCents];
        });

        $message = "Avaria registada: {$exchanged} botijas trocadas";
        if ($refunded) $message .= ' e '.$refunded.' reembolsadas ('.number_format($refundCents / 100, 2, ',', '.').' MT a devolver ao cliente)';

        return back()->with('success', $message.'.');
    }

    public function confirmCancel(Request $request, ProductSale $sale)
    {
        $order = $sale->order;
        $this->authorizeSalePoint($request, $order);
        $order->load(['items.product', 'items.damageEvents', 'customer', 'location']);
        $confirmedClosure = $order->dailyClosure ?? ($order->channel === 'unit'
            ? DailyStandClosure::where('location_id', $order->location_id)
                ->whereDate('business_date', $order->sold_at->toDateString())
                ->whereNull('cancelled_at')->first()
            : null);
        $canCancel = ! $order->cancelled_at && ! $confirmedClosure
            && ! $order->items->contains(fn (ProductSale $item) => $item->damageEvents->isNotEmpty());

        return view('sales.cancel', compact('sale', 'order', 'canCancel', 'confirmedClosure'));
    }

    public function cancel(Request $request, ProductSale $sale, InventoryBalances $balances, EmptyCylinderInventory $emptyInventory)
    {
        $this->authorizeSalePoint($request, $sale->order);
        abort_if($sale->order->dailyClosure, 409, 'Cancele o fecho diário para reverter esta venda.');
        $this->assertUnitSaleNotClosed($sale->order);
        $reason = $request->input('cancellation_reason');
        if (is_string($reason)) $request->merge(['cancellation_reason' => trim($reason)]);
        $data = $request->validate([
            'cancellation_reason' => ['required', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($request, $sale, $balances, $emptyInventory, $data) {
            $order = SaleOrder::whereKey($sale->sale_order_id)->lockForUpdate()->firstOrFail();
            abort_if($order->cancelled_at, 409, 'Esta venda já foi cancelada.');
            $unitLocation = null;
            if ($order->channel === 'unit') {
                $unitLocation = Location::whereKey($order->location_id)->lockForUpdate()->firstOrFail();
                $this->assertUnitSaleNotClosed($order);
            }
            $isWarehouseUnit = $unitLocation?->kind === 'warehouse';
            abort_if($order->items()->whereHas('damageEvents')->exists(), 409, 'Esta venda já tem trocas ou reembolsos.');

            foreach ($order->items()->orderBy('product_id')->get() as $item) {
                $product = $balances->lockProduct($item->product_id, true);
                if ($item->empty_product_id) {
                    $emptyInventory->reverse($item->empty_product_id, $item->quantity, $order->channel === 'unit' && ! $isWarehouseUnit ? $order->location_id : null);
                }
                $product->increment('quantity', $item->quantity);

                if ($order->channel === 'unit' && ! $isWarehouseUnit) {
                    $standBalance = ProductStandStock::firstOrCreate(
                        ['product_id' => $item->product_id, 'location_id' => $order->location_id],
                        ['quantity' => 0]
                    );
                    $standBalance->increment('quantity', $item->quantity);
                }
            }

            $cancelledAt = now();
            $order->update([
                'cancelled_at' => $cancelledAt,
                'cancelled_by_user_id' => $request->user()->id,
                'cancellation_reason' => $data['cancellation_reason'],
            ]);
            $order->items()->update(['cancelled_at' => $cancelledAt, 'cancelled_by_user_id' => $request->user()->id]);
        });

        return back()->with('success', 'Venda cancelada. Quantidade devolvida ao estoque.');
    }

    public function deliveryGuide(Request $request, ProductSale $sale, DeliveryGuidePdf $pdf)
    {
        $order = $sale->order;
        $this->authorizeSalePoint($request, $order);
        abort_unless($order->channel === 'wholesale', 404);
        abort_if($order->cancelled_at, 409, 'Não é possível gerar guia para uma venda cancelada.');

        return response($pdf->render($order->load('items.product', 'createdBy', 'customer')), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="guia-entrega-'.str_pad((string) $order->items->min('id'), 6, '0', STR_PAD_LEFT).'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function authorizeSalePoint(Request $request, SaleOrder $order): void
    {
        abort_unless($this->groupSalesQuery($request->user())->whereKey($order->id)->exists(), 403);
    }

    private function assertUnitSaleNotClosed(SaleOrder $order): void
    {
        if ($order->channel !== 'unit' || $order->location_id === null || $order->location?->kind === 'warehouse') return;
        abort_if(DailyStandClosure::where('location_id', $order->location_id)
            ->whereDate('business_date', $order->sold_at->toDateString())->whereNull('cancelled_at')->exists(),
            409, 'Esta venda já foi confirmada no fecho diário. Cancele o fecho antes de a corrigir.');
    }

    private function groupSalesQuery(User $user): Builder
    {
        $query = SaleOrder::query();
        if ($user->is_super_admin) return $query;

        $channels = [];
        if ($user->hasPermission('sales.wholesale.create')) $channels[] = 'wholesale';
        if ($user->hasPermission('sales.unit.create')) $channels[] = 'unit';
        $query->whereIn('channel', $channels);

        $groupIds = $user->groups()->pluck('access_groups.id');
        $query->where(function (Builder $query) use ($user, $groupIds) {
            $query->where('created_by_user_id', $user->id);
            if ($user->salesLocation?->kind === 'physical') {
                $query->orWhereHas('dailyClosure', fn (Builder $closures) => $closures->where('location_id', $user->salesLocation->id));
            }
            if ($groupIds->isNotEmpty()) {
                $query->orWhereHas('createdBy.groups', fn (Builder $groups) => $groups->whereIn('access_groups.id', $groupIds));
            }
        });

        if ($point = $user->salesLocation) {
            if ($point->kind === 'vehicle') {
                $query->where('vehicle_location_id', $point->id);
            } elseif ($point->kind === 'warehouse') {
                $query->where(fn (Builder $sales) => $sales->where('location_id', $point->id)
                    ->orWhere(fn (Builder $wholesale) => $wholesale->where('channel', 'wholesale')
                        ->whereNull('vehicle_location_id')));
            } else {
                $query->where(fn (Builder $sales) => $sales->where('location_id', $point->id)
                    ->orWhere(fn (Builder $wholesale) => $wholesale->where('channel', 'wholesale')
                        ->where('created_by_user_id', $user->id)));
            }
        }

        return $query;
    }

    private function normalizeLegacyItems(Request $request): void
    {
        if (! $request->has('items') && $request->has('product_id')) {
            $request->merge(['items' => [[
                'product_id' => $request->input('product_id'),
                'quantity' => $request->input('quantity'),
            ]]]);
        }
    }
}
