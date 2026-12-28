<?php

namespace App\Http\Controllers;

use App\Models\DailyStandClosure;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductAllocation;
use App\Models\ProductSale;
use App\Models\ProductStandStock;
use App\Models\SaleOrder;
use App\Services\InventoryBalances;
use App\Services\EmptyCylinderInventory;
use App\Services\PendingStandClosures;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DailyStandClosureController extends Controller
{
    public function index(Request $request, PendingStandClosures $pendingClosures)
    {
        $data = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'history_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'location_id' => ['nullable', 'integer', 'exists:locations,id'],
        ]);
        $point = $request->user()->is_super_admin ? null : $request->user()->salesLocation;
        abort_if($point && ! in_array($point->kind, ['physical', 'warehouse'], true), 403);
        if ($point?->kind === 'warehouse') $point = null;
        abort_if($point && isset($data['location_id']) && $point->id !== (int) $data['location_id'], 403);
        $stands = Location::where('kind', 'physical')->where('is_sales_point', true)->orderBy('name')->get();
        if ($point) $stands = $stands->where('id', $point->id)->values();
        $date = $data['date'] ?? now()->toDateString();
        $historyDate = $data['history_date'] ?? now()->toDateString();
        $locationId = isset($data['location_id']) ? (int) $data['location_id'] : $point?->id;
        abort_if($locationId && ! $stands->contains('id', $locationId), 403);
        $standIds = $stands->pluck('id');
        $digitalByLocation = $this->digitalSalesOnDate($standIds->all(), $date);
        $sentByLocation = ProductAllocation::whereIn('location_id', $standIds)->whereNull('cancelled_at')
            ->whereRaw('DATE(COALESCE(allocation_date, created_at)) = ?', [$date])
            ->select('location_id', 'product_id')->selectRaw('SUM(quantity) as sent_quantity')
            ->groupBy('location_id', 'product_id')->get()->groupBy('location_id')
            ->map(fn ($rows) => $rows->mapWithKeys(fn ($row) => [$row->product_id => (int) $row->sent_quantity]));
        $balancesByLocation = ProductStandStock::whereIn('location_id', $standIds)
            ->whereRaw('(quantity > damaged_quantity OR empty_quantity > 0)')
            ->get()->groupBy('location_id')
            ->map(fn ($rows) => $rows->mapWithKeys(fn (ProductStandStock $stock) => [$stock->product_id => $stock->available_quantity]));
        $emptyBalancesByLocation = ProductStandStock::whereIn('location_id', $standIds)->where('empty_quantity', '>', 0)
            ->get()->groupBy('location_id')
            ->map(fn ($rows) => $rows->mapWithKeys(fn (ProductStandStock $stock) => [$stock->product_id => $stock->empty_quantity]));
        $existingByLocation = DailyStandClosure::whereIn('location_id', $standIds)
            ->whereDate('business_date', $date)->whereNull('cancelled_at')->get()->keyBy('location_id');
        $relevantIds = $sentByLocation->keys()->merge($balancesByLocation->keys())->merge($digitalByLocation->keys())
            ->merge($existingByLocation->keys())->unique();
        $allProductIds = $sentByLocation->values()->flatMap(fn ($rows) => $rows->keys())
            ->merge($balancesByLocation->values()->flatMap(fn ($rows) => $rows->keys()))
            ->merge($digitalByLocation->values()->flatMap(fn ($rows) => $rows->keys()))->unique();
        $products = Product::withTrashed()->whereIn('id', $allProductIds)->get()->keyBy('id');
        $exchangeProducts = Product::orderBy('weight_kg')->orderBy('brand')->get(['id', 'brand', 'weight_kg'])->keyBy('id');
        $closingStands = $stands->filter(fn (Location $stand) => $relevantIds->contains($stand->id))
            ->map(function (Location $stand) use ($sentByLocation, $balancesByLocation, $emptyBalancesByLocation, $digitalByLocation, $existingByLocation) {
                $sent = $sentByLocation->get($stand->id, collect());
                $standBalances = $balancesByLocation->get($stand->id, collect());
                $emptyBalances = $emptyBalancesByLocation->get($stand->id, collect());
                $digitalSales = $digitalByLocation->get($stand->id, collect());

                return [
                    'stand' => $stand,
                    'sent' => $sent,
                    'standBalances' => $standBalances,
                    'emptyBalances' => $emptyBalances,
                    'digitalSales' => $digitalSales,
                    'productIds' => $sent->keys()->merge($standBalances->keys())->merge($digitalSales->keys())->unique()->sort()->values(),
                    'existing' => $existingByLocation->get($stand->id),
                ];
            })->values();
        $sentTotal = $closingStands->sum(fn ($row) => $row['sent']->sum());
        $closedCount = $closingStands->filter(fn ($row) => $row['existing'] !== null)->count();
        $selectedClosingStand = $locationId ? $closingStands->first(fn ($row) => $row['stand']->id === $locationId) : null;
        $pendingEarlierClosure = $selectedClosingStand && ! $selectedClosingStand['existing']
            ? $pendingClosures->firstForLocationBefore($selectedClosingStand['stand']->id, $date) : null;
        $history = DailyStandClosure::with(['items.product', 'exchanges.soldProduct', 'exchanges.returnedProduct', 'location', 'createdBy', 'saleOrder'])
            ->when($point, fn ($query) => $query->where('location_id', $point->id))
            ->whereDate('business_date', $historyDate)
            ->orderByDesc('business_date')->orderByDesc('id')->paginate(25)->withQueryString();

        return view('sales.daily-closings', compact('date', 'historyDate', 'locationId', 'closingStands', 'selectedClosingStand', 'pendingEarlierClosure', 'sentTotal', 'closedCount', 'products', 'exchangeProducts', 'history'));
    }

    public function printReport(Request $request)
    {
        $date = $request->validate(['date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today']])['date'];
        $point = $request->user()->is_super_admin ? null : $request->user()->salesLocation;
        abort_if($point && ! in_array($point->kind, ['physical', 'warehouse'], true), 403);
        $standId = $point?->kind === 'physical' ? $point->id : null;

        $closures = DailyStandClosure::with(['location', 'items.product', 'exchanges.soldProduct', 'exchanges.returnedProduct'])
            ->whereDate('business_date', $date)->whereNull('cancelled_at')
            ->when($standId, fn ($query) => $query->where('location_id', $standId))
            ->get()->keyBy('location_id');
        $sales = ProductSale::with(['product', 'location'])
            ->whereDate('sold_at', $date)->whereNull('cancelled_at')
            ->whereHas('order', fn ($query) => $query->whereNull('cancelled_at'))
            ->whereIn('channel', ['unit', 'wholesale'])->get()
            ->filter(fn (ProductSale $sale) => $sale->quantity > $sale->refunded_quantity);
        $standSales = $sales->where('channel', 'unit')
            ->filter(fn (ProductSale $sale) => $sale->location?->kind === 'physical' && (! $standId || $sale->location_id === $standId))
            ->groupBy('location_id');
        $standIds = $standSales->keys()->merge($closures->keys())->unique();
        $stands = Location::whereIn('id', $standIds)->orderBy('name')->get()->map(fn (Location $stand) => [
            'location' => $stand,
            'sales' => $this->reportLines($standSales->get($stand->id, collect())),
            'closure' => $closures->get($stand->id),
        ]);
        $wholesale = $standId ? collect() : $this->reportLines($sales->where('channel', 'wholesale'));
        $warehouseUnit = $standId ? collect() : $this->reportLines($sales->where('channel', 'unit')
            ->filter(fn (ProductSale $sale) => $sale->location?->kind === 'warehouse'));
        $totalCents = $stands->sum(fn (array $stand) => $stand['sales']->sum('amount_cents'))
            + $wholesale->sum('amount_cents') + $warehouseUnit->sum('amount_cents');

        return response()->view('sales.daily-closings-print', compact('date', 'stands', 'wholesale', 'warehouseUnit', 'totalCents', 'standId'))
            ->header('Cache-Control', 'private, no-store');
    }

    private function reportLines($sales)
    {
        return $sales->groupBy(fn (ProductSale $sale) => $sale->product_id.'|'.($sale->channel === 'unit' && $sale->empty_product_id === null ? 'no_exchange' : 'exchange'))
            ->map(function ($items) {
                $first = $items->sortBy(fn (ProductSale $sale) => ($sale->sold_at ?? $sale->created_at)->format('Y-m-d H:i:s').'-'.str_pad((string) $sale->id, 12, '0', STR_PAD_LEFT))->first();
                return [
                    'product' => $first->product?->label ?? 'Produto removido',
                    'mode' => $first->channel === 'wholesale' ? 'Grosso' : ($first->empty_product_id === null ? 'Botija com gás' : 'Gás'),
                    'quantity' => $items->sum(fn (ProductSale $sale) => $sale->quantity - $sale->refunded_quantity),
                    'amount_cents' => $items->sum(fn (ProductSale $sale) => ($sale->quantity - $sale->refunded_quantity) * (int) round((float) $sale->unit_price * 100)),
                    'company_stock_before' => $first->full_before,
                ];
            })->sortBy(fn (array $line) => $line['product'].'|'.$line['mode'])->values();
    }

    public function store(Request $request, InventoryBalances $balances, EmptyCylinderInventory $emptyInventory, PendingStandClosures $pendingClosures)
    {
        $data = $request->validate([
            'business_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'location_id' => ['required', 'integer', Rule::exists('locations', 'id')->where('kind', 'physical')->where('is_sales_point', true)],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.full_return' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'lines.*.empty_return' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'lines.*.no_exchange_quantity' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'lines.*.sold_quantity' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'lines.*.empty_stock_return' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'exchanges' => ['nullable', 'array', 'max:100'],
            'exchanges.*.sold_product_id' => ['required', 'integer', 'exists:products,id'],
            'exchanges.*.returned_product_id' => ['required', 'integer', 'exists:products,id'],
            'exchanges.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'difference_reason' => ['nullable', 'string', 'max:1000'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $point = $request->user()->is_super_admin ? null : $request->user()->salesLocation;
        abort_if($point && ($point->kind === 'physical' ? $point->id !== (int) $data['location_id'] : $point->kind !== 'warehouse'), 403);

        DB::transaction(function () use ($request, $data, $balances, $emptyInventory, $pendingClosures) {
                $stand = Location::whereKey($data['location_id'])->where('kind', 'physical')
                    ->where('is_sales_point', true)->lockForUpdate()->firstOrFail();
                if (DailyStandClosure::where('location_id', $stand->id)->whereDate('business_date', $data['business_date'])->whereNull('cancelled_at')->exists()) {
                    throw ValidationException::withMessages(['business_date' => 'Esta banca já tem fecho registado para o dia.']);
                }
                $pending = $pendingClosures->firstForLocationBefore($stand->id, $data['business_date']);
                if ($pending) {
                    $day = Carbon::parse($pending->business_date)->format('d/m/Y');
                    throw ValidationException::withMessages(['business_date' => "Feche primeiro {$stand->name} no dia {$day} antes de registar este fecho."]);
                }
                $digitalSales = $this->digitalSalesOnDate([$stand->id], $data['business_date'])->get($stand->id, collect());
                $sent = $this->sentOnDate($stand->id, $data['business_date']);
                $standBalances = $this->standBalances($stand->id);
                $submitted = collect($data['lines'])->keys()->map(fn ($id) => (int) $id)->sort()->values()->all();
                $expected = $sent->keys()->merge($standBalances->keys())->merge($digitalSales->keys())
                    ->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
                if ($expected === [] || $submitted !== $expected) {
                    throw ValidationException::withMessages(['lines' => 'Informe as devoluções de todos os produtos enviados ou ainda pendentes nesta banca.']);
                }

                $exchangeRows = [];
                $crossSold = [];
                foreach ($data['exchanges'] ?? [] as $index => $exchange) {
                    $soldId = (int) $exchange['sold_product_id'];
                    $returnedId = (int) $exchange['returned_product_id'];
                    if (! in_array($soldId, $expected, true) || $soldId === $returnedId) {
                        throw ValidationException::withMessages(["exchanges.{$index}.sold_product_id" => 'Selecione um modelo enviado à banca e um modelo vazio diferente.']);
                    }
                    $soldProduct = Product::whereKey($soldId)->firstOrFail();
                    $returnedProduct = Product::whereKey($returnedId)->firstOrFail();
                    if (! $soldProduct->allow_model_exchange) {
                        throw ValidationException::withMessages(["exchanges.{$index}.sold_product_id" => 'Este produto não permite troca por outro modelo no fecho diário.']);
                    }
                    if ((float) $soldProduct->weight_kg !== (float) $returnedProduct->weight_kg) {
                        throw ValidationException::withMessages(["exchanges.{$index}.returned_product_id" => 'A botija vazia recebida deve ter os mesmos kg da botija vendida.']);
                    }
                    $quantity = (int) $exchange['quantity'];
                    $crossSold[$soldId] = ($crossSold[$soldId] ?? 0) + $quantity;
                    $exchangeRows[] = compact('soldId', 'returnedId', 'quantity');
                }

                $prepared = [];
                $hasDifference = false;
                foreach ($expected as $productId) {
                    $product = $balances->lockProduct($productId);
                    $line = $data['lines'][$productId];
                    $sentQuantity = (int) ($sent[$productId] ?? 0);
                    $digital = $digitalSales->get($productId, ['quantity' => 0, 'no_exchange_quantity' => 0, 'total_cents' => 0]);
                    $digitalSold = $digital['quantity'];
                    $digitalNoExchange = $digital['no_exchange_quantity'];
                    $digitalTotal = $digital['total_cents'] / 100;
                    $full = (int) $line['full_return'];
                    $empty = (int) $line['empty_return'];
                    $noExchange = (int) ($line['no_exchange_quantity'] ?? 0);
                    $emptyStockReturn = (int) ($line['empty_stock_return'] ?? 0);
                    if (! empty($line['sold_quantity'])) {
                        throw ValidationException::withMessages(["lines.{$productId}.sold_quantity" => 'Para botijas com gás, as vazias devolvidas já determinam as vendas.']);
                    }
                    $sold = $empty + $noExchange + ($crossSold[$productId] ?? 0);
                    $returned = $full + $sold;
                    $stock = ProductStandStock::where('product_id', $productId)->where('location_id', $stand->id)->lockForUpdate()->first();
                    if (! $stock || $stock->available_quantity < $returned) {
                        throw ValidationException::withMessages(["lines.{$productId}.full_return" => "{$product->label}: a banca não tem botijas suficientes para confirmar estas devoluções."]);
                    }
                    if ($stock->empty_quantity < $emptyStockReturn) {
                        throw ValidationException::withMessages(["lines.{$productId}.empty_stock_return" => "{$product->label}: a banca não tem esta quantidade de vazias para devolver."]);
                    }
                    $debtBefore = $stock->debt_quantity;
                    $debtAfter = $stock->available_quantity - $returned;
                    $openingFull = $stock->available_quantity + $digitalSold;
                    $digitalExchange = $digitalSold - $digitalNoExchange;
                    $openingEmpty = $stock->empty_quantity >= $digitalExchange
                        ? $stock->empty_quantity - $digitalExchange : null;
                    $openingDamaged = $stock->damaged_quantity;
                    $hasDifference = $hasDifference || $debtAfter > 0 || $stock->empty_quantity > $emptyStockReturn;
                    if (($empty > 0 || ($crossSold[$productId] ?? 0) > 0) && ! $product->isReadyForSale()) {
                        throw ValidationException::withMessages(["lines.{$productId}.empty_return" => "{$product->label}: falta definir o preço da venda de gás."]);
                    }
                    if ($noExchange > 0 && ((float) $product->purchase_price <= 0 || (float) $product->unit_no_exchange_price <= 0)) {
                        throw ValidationException::withMessages(["lines.{$productId}.no_exchange_quantity" => "{$product->label}: falta definir o preço da venda de botija com gás."]);
                    }
                    if ($sold > 0 && $product->quantity < $sold) {
                        throw ValidationException::withMessages(["lines.{$productId}.empty_return" => "{$product->label}: não é possível registar a venda com o estoque ou preços atuais."]);
                    }
                    $prepared[] = compact('product', 'stock', 'sentQuantity', 'digitalSold', 'digitalNoExchange', 'digitalTotal', 'sold', 'full', 'empty', 'noExchange', 'returned', 'emptyStockReturn', 'debtBefore', 'debtAfter', 'openingFull', 'openingEmpty', 'openingDamaged');
                }
                if ($hasDifference && blank($data['difference_reason'] ?? null)) {
                    throw ValidationException::withMessages(['difference_reason' => 'Indique o motivo das botijas com gás ou vazias que ficaram por devolver na banca.']);
                }
                if ($sent->sum() === 0 && collect($prepared)->every(fn ($row) => $row['returned'] === 0 && $row['emptyStockReturn'] === 0 && $row['digitalSold'] === 0)) {
                    throw ValidationException::withMessages(['lines' => 'Não há envios nem devoluções para registar neste dia.']);
                }

                $soldAt = Carbon::parse($data['business_date'])->setTimeFrom(now());
                $hasSales = collect($prepared)->contains(fn ($row) => $row['sold'] > 0);
                $order = $hasSales ? SaleOrder::create([
                    'channel' => 'unit', 'location_id' => $stand->id,
                    'created_by_user_id' => $request->user()->id,
                    'note' => 'Fecho diário da banca em '.$data['business_date'], 'sold_at' => $soldAt,
                ]) : null;
                $closure = DailyStandClosure::create([
                    'location_id' => $stand->id, 'business_date' => $data['business_date'],
                    'sale_order_id' => $order?->id, 'created_by_user_id' => $request->user()->id,
                    'difference_reason' => $hasDifference ? trim($data['difference_reason']) : null,
                    'note' => $data['note'] ?? null,
                ]);
                $crossFullBefore = [];
                foreach ($prepared as $row) {
                    ['product' => $product, 'stock' => $stock, 'sentQuantity' => $sentQuantity,
                        'digitalSold' => $digitalSold, 'digitalNoExchange' => $digitalNoExchange, 'digitalTotal' => $digitalTotal,
                        'sold' => $sold, 'full' => $full, 'empty' => $empty, 'noExchange' => $noExchange, 'returned' => $returned,
                        'emptyStockReturn' => $emptyStockReturn, 'debtBefore' => $debtBefore, 'debtAfter' => $debtAfter,
                        'openingFull' => $openingFull, 'openingEmpty' => $openingEmpty, 'openingDamaged' => $openingDamaged] = $row;
                    $fullBefore = $product->quantity;
                    $emptyBefore = $product->empty_quantity;
                    $crossFullBefore[$product->id] = $fullBefore - $empty - $noExchange;
                    if ($returned > 0) $stock->decrement('quantity', $returned);
                    if ($emptyStockReturn > 0) $stock->decrement('empty_quantity', $emptyStockReturn);
                    $stock->update(['debt_quantity' => $debtAfter]);
                    $emptyProduct = null;
                    if ($sold > 0) $product->decrement('quantity', $sold);
                    if ($empty > 0) $emptyProduct = $emptyInventory->receive($product, $empty);
                    $closure->items()->create([
                        'product_id' => $product->id, 'empty_product_id' => $emptyProduct?->id,
                        'sent_quantity' => $sentQuantity,
                        'digital_sold_quantity' => $digitalSold, 'digital_no_exchange_quantity' => $digitalNoExchange,
                        'digital_sales_total' => $digitalTotal,
                        'sold_quantity' => $sold, 'no_exchange_quantity' => $noExchange,
                        'no_exchange_unit_price' => $product->unit_no_exchange_price ?? 0,
                        'full_return_quantity' => $full,
                        'empty_return_quantity' => $empty, 'empty_stock_return_quantity' => $emptyStockReturn,
                        'debt_before_quantity' => $debtBefore, 'debt_after_quantity' => $debtAfter,
                        'opening_full_quantity' => $openingFull, 'opening_empty_quantity' => $openingEmpty,
                        'opening_damaged_quantity' => $openingDamaged,
                        'unit_price' => $product->unit_price, 'unit_cost' => $product->purchase_price,
                    ]);
                    if ($empty > 0) {
                        ProductSale::create([
                            'sale_order_id' => $order->id, 'product_id' => $product->id,
                            'empty_product_id' => $emptyProduct?->id,
                            'channel' => 'unit', 'location_id' => $stand->id,
                            'quantity' => $empty, 'unit_price' => $product->unit_price,
                            'unit_cost' => $product->purchase_price,
                            'created_by_user_id' => $request->user()->id,
                            'note' => 'Fecho diário #'.$closure->id, 'sold_at' => $soldAt,
                            'full_before' => $fullBefore, 'full_after' => $fullBefore - $empty,
                            'empty_before' => $emptyBefore, 'empty_after' => $emptyBefore + $empty,
                        ]);
                    }
                    if ($noExchange > 0) {
                        ProductSale::create([
                            'sale_order_id' => $order->id, 'product_id' => $product->id,
                            'channel' => 'unit', 'location_id' => $stand->id,
                            'quantity' => $noExchange, 'unit_price' => $product->unit_no_exchange_price,
                            'unit_cost' => $product->purchase_price,
                            'created_by_user_id' => $request->user()->id,
                            'note' => 'Fecho diário #'.$closure->id.' · Sem troca', 'sold_at' => $soldAt,
                            'full_before' => $fullBefore - $empty, 'full_after' => $fullBefore - $empty - $noExchange,
                            'empty_before' => $emptyBefore + $empty, 'empty_after' => $emptyBefore + $empty,
                        ]);
                    }
                }
                foreach ($exchangeRows as ['soldId' => $soldId, 'returnedId' => $returnedId, 'quantity' => $quantity]) {
                    $soldProduct = $balances->lockProduct($soldId);
                    $returnedProduct = $balances->lockProduct($returnedId);
                    $returnedFullBefore = $returnedProduct->quantity;
                    $returnedEmptyBefore = $returnedProduct->empty_quantity;
                    $soldEmpty = $soldProduct->empty_quantity;
                    $emptyInventory->receive($returnedProduct, $quantity);
                    $closure->exchanges()->create([
                        'sold_product_id' => $soldId, 'returned_product_id' => $returnedId, 'quantity' => $quantity,
                    ]);
                    ProductSale::create([
                        'sale_order_id' => $order->id, 'product_id' => $soldId, 'empty_product_id' => $returnedId,
                        'channel' => 'unit', 'location_id' => $stand->id,
                        'quantity' => $quantity, 'unit_price' => $soldProduct->unit_price,
                        'unit_cost' => $soldProduct->purchase_price,
                        'created_by_user_id' => $request->user()->id,
                        'note' => 'Fecho diário #'.$closure->id.' · Troca de modelo', 'sold_at' => $soldAt,
                        'full_before' => $crossFullBefore[$soldId], 'full_after' => $crossFullBefore[$soldId] - $quantity,
                        'empty_before' => $soldEmpty, 'empty_after' => $soldEmpty,
                        'received_full_before' => $returnedFullBefore, 'received_full_after' => $returnedFullBefore,
                        'received_empty_before' => $returnedEmptyBefore, 'received_empty_after' => $returnedEmptyBefore + $quantity,
                    ]);
                    $crossFullBefore[$soldId] -= $quantity;
                }
        });

        return redirect()->route('daily-closings.index', ['date' => $data['business_date'], 'history_date' => $data['business_date'], 'location_id' => $data['location_id']])
            ->with('success', 'Fecho diário registado. As vendas e eventuais botijas em dívida foram contabilizadas.');
    }

    public function cancel(Request $request, DailyStandClosure $closure, InventoryBalances $balances, EmptyCylinderInventory $emptyInventory)
    {
        $this->authorizeLocation($request, $closure);
        $data = $request->validate(['cancellation_reason' => ['required', 'string', 'max:500']]);
        DB::transaction(function () use ($request, $closure, $balances, $emptyInventory, $data) {
            $stand = Location::whereKey($closure->location_id)->lockForUpdate()->firstOrFail();
            $closure = DailyStandClosure::with(['items', 'exchanges'])->whereKey($closure->id)->lockForUpdate()->firstOrFail();
            abort_if($closure->cancelled_at, 409, 'Este fecho já foi cancelado.');
            abort_if(DailyStandClosure::where('location_id', $stand->id)->whereDate('business_date', '>', $closure->business_date)
                ->whereNull('cancelled_at')->exists(), 409, 'Cancele primeiro os fechos posteriores desta banca.');
            $order = $closure->saleOrder;
            abort_if($order && $order->items()->whereHas('damageEvents')->exists(), 409, 'O fecho já tem trocas ou reembolsos.');
            $prepared = [];
            foreach ($closure->items->sortBy('product_id') as $item) {
                $product = $balances->lockProduct($item->product_id, true);
                if ($balances->centralQuantity($product) < $item->full_return_quantity
                    || $product->quantity > 1000000000 - $item->sold_quantity) {
                    throw ValidationException::withMessages(['cancellation_reason' => "Não é possível reverter {$product->label}: o saldo do armazém mudou após este fecho."]);
                }
                if ($balances->centralEmptyQuantity($product) < $item->empty_return_quantity + $item->empty_stock_return_quantity
                    + $closure->exchanges->where('returned_product_id', $product->id)->sum('quantity')) {
                    throw ValidationException::withMessages(['cancellation_reason' => "Não é possível reverter {$product->label}: as vazias recebidas já saíram do armazém."]);
                }
                $standStock = ProductStandStock::where('product_id', $product->id)->where('location_id', $stand->id)->lockForUpdate()->first();
                if (! $standStock || ($item->debt_after_quantity !== null && $standStock->debt_quantity !== $item->debt_after_quantity)) {
                    throw ValidationException::withMessages(['cancellation_reason' => "Não é possível reverter {$product->label}: a dívida da banca mudou após este fecho."]);
                }
                $prepared[] = [$item, $product, $standStock];
            }
            foreach ($closure->exchanges->groupBy('returned_product_id') as $returnedId => $exchanges) {
                $returnedProduct = $balances->lockProduct((int) $returnedId, true);
                if ($balances->centralEmptyQuantity($returnedProduct) < $exchanges->sum('quantity')) {
                    throw ValidationException::withMessages(['cancellation_reason' => "Não é possível reverter {$returnedProduct->label}: as vazias recebidas já saíram do armazém."]);
                }
            }
            foreach ($closure->exchanges as $exchange) {
                $emptyInventory->reverse($exchange->returned_product_id, $exchange->quantity);
            }
            foreach ($prepared as [$item, $product, $standStock]) {
                if ($item->empty_product_id && $item->empty_return_quantity > 0) {
                    $emptyInventory->reverse($item->empty_product_id, $item->empty_return_quantity);
                }
                $standStock->increment('quantity', $item->full_return_quantity + $item->sold_quantity);
                if ($item->debt_before_quantity !== null) $standStock->update(['debt_quantity' => $item->debt_before_quantity]);
                if ($item->empty_stock_return_quantity > 0) {
                    ProductStandStock::where('product_id', $product->id)->where('location_id', $stand->id)
                        ->increment('empty_quantity', $item->empty_stock_return_quantity);
                }
                if ($item->sold_quantity > 0) $product->increment('quantity', $item->sold_quantity);
            }
            $closure->update([
                'cancelled_at' => now(), 'cancelled_by_user_id' => $request->user()->id,
                'cancellation_reason' => trim($data['cancellation_reason']),
            ]);
            if ($order) {
                $order->update([
                    'cancelled_at' => now(), 'cancelled_by_user_id' => $request->user()->id,
                    'cancellation_reason' => trim($data['cancellation_reason']),
                ]);
                $order->items()->update(['cancelled_at' => $order->cancelled_at, 'cancelled_by_user_id' => $request->user()->id]);
            }
        });

        return back()->with('success', 'Fecho cancelado e saldos revertidos.');
    }

    private function authorizeLocation(Request $request, DailyStandClosure $closure): void
    {
        $point = $request->user()->is_super_admin ? null : $request->user()->salesLocation;
        abort_if($point && ($point->kind === 'physical' ? $point->id !== $closure->location_id : $point->kind !== 'warehouse'), 403);
    }

    private function sentOnDate(int $locationId, string $date)
    {
        return ProductAllocation::where('location_id', $locationId)->whereNull('cancelled_at')
            ->whereRaw('DATE(COALESCE(allocation_date, created_at)) = ?', [$date])
            ->select('product_id')->selectRaw('SUM(quantity) as sent_quantity')->groupBy('product_id')
            ->pluck('sent_quantity', 'product_id')->map(fn ($quantity) => (int) $quantity);
    }

    private function digitalSalesOnDate(array $locationIds, string $date)
    {
        if ($locationIds === []) return collect();

        return SaleOrder::with(['items' => fn ($query) => $query->whereNull('cancelled_at')])
            ->where('channel', 'unit')->whereIn('location_id', $locationIds)
            ->whereDate('sold_at', $date)->whereNull('cancelled_at')
            ->whereDoesntHave('dailyClosure')->get()
            ->groupBy('location_id')->map(fn ($orders) => $orders->flatMap(fn ($order) => $order->items)
                ->groupBy('product_id')->map(function ($items) {
                    $active = $items->filter(fn (ProductSale $item) => $item->quantity > $item->refunded_quantity);

                    return [
                        'quantity' => $active->sum(fn (ProductSale $item) => $item->quantity - $item->refunded_quantity),
                        'no_exchange_quantity' => $active->sum(fn (ProductSale $item) =>
                            $item->empty_product_id === null ? $item->quantity - $item->refunded_quantity : 0),
                        'total_cents' => $active->sum(fn (ProductSale $item) =>
                            ($item->quantity - $item->refunded_quantity) * (int) round((float) $item->unit_price * 100)),
                    ];
                })->filter(fn ($totals) => $totals['quantity'] > 0));
    }

    private function standBalances(int $locationId)
    {
        return ProductStandStock::where('location_id', $locationId)
            ->whereRaw('(quantity > damaged_quantity OR empty_quantity > 0)')
            ->get()->mapWithKeys(fn (ProductStandStock $stock) => [$stock->product_id => $stock->available_quantity]);
    }
}
