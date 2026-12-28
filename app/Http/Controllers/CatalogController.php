<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\DailyStandClosureItem;
use App\Models\Product;
use App\Models\ProductAllocation;
use App\Models\ProductSale;
use App\Models\ProductStockEntry;
use App\Models\ProductStandStock;
use App\Models\StockDamageEvent;
use App\Models\SupplierOrderItem;
use App\Services\InventoryBalances;
use App\Services\StockReportPdf;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CatalogController extends Controller
{
    public function products(InventoryBalances $balances)
    {
        $products = Product::withExists('stockEntries')->orderBy('brand')->orderBy('weight_kg')->get();
        $centralPhysical = $products->mapWithKeys(fn (Product $product) => [$product->id => $balances->centralPhysicalQuantity($product)]);
        $centralEmpty = $products->mapWithKeys(fn (Product $product) => [$product->id => $balances->centralEmptyQuantity($product)]);
        $warehouseFull = $centralPhysical->sum();
        $warehouseEmpty = $centralEmpty->sum();
        $warehouseDamaged = $products->sum('damaged_quantity');
        return view('catalog.products', [
            'products' => $products,
            'centralPhysical' => $centralPhysical,
            'centralAvailable' => $products->mapWithKeys(fn (Product $product) => [$product->id => $centralPhysical[$product->id] - $product->damaged_quantity]),
            'centralEmpty' => $centralEmpty,
            'outsideBalances' => $products->mapWithKeys(fn (Product $product) => [$product->id => [
                'full' => $product->quantity - $centralPhysical[$product->id],
                'empty' => $product->empty_quantity - $centralEmpty[$product->id],
            ]]),
            'archivedProducts' => Product::onlyTrashed()->orderByDesc('deleted_at')->get(),
            'stockEntries' => ProductStockEntry::with(['product', 'createdBy'])->latest('id')->paginate(50),
            'warehouseFull' => $warehouseFull,
            'warehouseEmpty' => $warehouseEmpty,
            'warehouseDamaged' => $warehouseDamaged,
        ]);
    }

    public function createProduct()
    {
        return view('catalog.create-product');
    }

    public function productHistory(Product $product, Request $request)
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $filters = array_filter($filters, fn ($value) => $value !== null && $value !== '');
        $events = collect();
        $add = function ($date, string $type, int $quantity, string $place, string $description, string $user, string $status = 'Registado', ?int $balanceBefore = null, ?int $balanceAfter = null, ?int $emptyBefore = null, ?int $emptyAfter = null) use ($events) {
            if ($quantity === 0 || $date === null) return;
            $events->push(compact('date', 'type', 'quantity', 'place', 'description', 'user', 'status', 'balanceBefore', 'balanceAfter', 'emptyBefore', 'emptyAfter'));
        };

        foreach (ProductStockEntry::with('createdBy')->where('product_id', $product->id)->get() as $entry) {
            $kind = $entry->stock_kind === 'empty' ? 'vazias' : 'com gás';
            $isCorrection = $entry->source === 'correction';
            $add($entry->created_at, $isCorrection ? 'Correção de estoque' : 'Entrada de estoque',
                $isCorrection ? -(int) $entry->quantity_removed : (int) $entry->quantity_added,
                'Armazém central', ($entry->note ?: ($entry->source === 'opening' ? 'Saldo inicial registado no sistema' : 'Entrada')).' · '.$kind,
                $entry->createdBy?->name ?? '—', 'Registado',
                $entry->stock_kind === 'empty' ? null : (int) $entry->quantity_before,
                $entry->stock_kind === 'empty' ? null : (int) $entry->quantity_after,
                $entry->stock_kind === 'empty' ? (int) $entry->quantity_before : null,
                $entry->stock_kind === 'empty' ? (int) $entry->quantity_after : null);
        }
        foreach (ProductAllocation::with(['location', 'createdBy'])->where('product_id', $product->id)->get() as $allocation) {
            $add($allocation->created_at, 'Alocação à banca', (int) $allocation->quantity,
                $allocation->location?->name ?? 'Local removido', 'Saída do armazém para a banca',
                $allocation->createdBy?->name ?? '—', $allocation->cancelled_at ? 'Cancelada' : 'Ativa');
        }
        foreach (ProductSale::with(['order', 'location', 'createdBy'])->where('product_id', $product->id)->get() as $sale) {
            $add($sale->sold_at ?? $sale->created_at, $sale->channel === 'wholesale' ? 'Venda a grosso' : 'Venda por unidade',
                (int) $sale->quantity, $sale->location?->name ?? 'Armazém central',
                'Venda #'.($sale->sale_order_id ?? $sale->id).($sale->truck_plate ? ' · '.$sale->truck_plate : ''),
                $sale->createdBy?->name ?? '—', $sale->cancelled_at || $sale->order?->cancelled_at ? 'Cancelada' : 'Registada',
                $sale->full_before, $sale->full_after, $sale->empty_before, $sale->empty_after);
        }
        foreach (ProductSale::with(['product', 'order.dailyClosure', 'location', 'createdBy'])
            ->where('empty_product_id', $product->id)->where('product_id', '!=', $product->id)->get() as $sale) {
            $closure = $sale->order?->dailyClosure;
            $add($sale->created_at, 'Entrada de vazias por troca na venda', (int) $sale->quantity,
                $closure ? 'Armazém central' : ($sale->location?->name ?? 'Armazém central'),
                'Venda #'.($sale->sale_order_id ?? $sale->id).' · cliente entregou '.$product->label
                    .' e levou '.($sale->product?->label ?? 'Produto removido'),
                $sale->createdBy?->name ?? '—', $sale->cancelled_at || $sale->order?->cancelled_at ? 'Cancelada' : 'Registada',
                $sale->received_full_before, $sale->received_full_after,
                $sale->received_empty_before, $sale->received_empty_after);
        }
        foreach (DailyStandClosureItem::with(['closure.location', 'closure.createdBy'])->where('product_id', $product->id)->get() as $item) {
            $closure = $item->closure;
            if (! $closure) continue;
            $place = $closure->location?->name ?? 'Banca removida';
            $status = $closure->cancelled_at ? 'Cancelado' : 'Confirmado';
            $user = $closure->createdBy?->name ?? '—';
            $add($closure->created_at, 'Cheias devolvidas', (int) $item->full_return_quantity, $place, 'Fecho diário #'.$closure->id, $user, $status);
            $add($closure->created_at, 'Vazias devolvidas', (int) $item->empty_return_quantity + (int) $item->empty_stock_return_quantity, $place, 'Fecho diário #'.$closure->id, $user, $status);
        }
        foreach (StockDamageEvent::with('createdBy')->where('product_id', $product->id)->get() as $damage) {
            $add($damage->created_at, $damage->kind === 'supplier_replacement' ? 'Reposição de avariadas' : 'Avaria / devolução',
                (int) $damage->quantity, 'Armazém central', $damage->reason ?? 'Ocorrência #'.$damage->id,
                $damage->createdBy?->name ?? '—', $damage->cancelled_at ? 'Cancelada' : 'Registada');
        }
        foreach (SupplierOrderItem::with(['order.createdBy', 'receipts.createdBy'])->where('product_id', $product->id)->get() as $item) {
            $order = $item->order;
            if (! $order) continue;
            $add($order->created_at, 'Encomenda ao fornecedor', (int) $item->quantity,
                'Fornecedor', 'Encomenda #'.$order->id.' · vazias enviadas', $order->createdBy?->name ?? '—',
                $order->status === 'cancelled' ? 'Cancelada' : 'Registada');
            foreach ($item->receipts as $receipt) {
                $add($receipt->received_at ?? $receipt->created_at, 'Receção da encomenda', (int) $receipt->quantity,
                    'Armazém central', 'Encomenda #'.$order->id.' · vazias convertidas em cheias'.($receipt->supplier_guide_reference ? ' · Guia '.$receipt->supplier_guide_reference : ''), $receipt->createdBy?->name ?? '—',
                    'Registado', $receipt->full_before, $receipt->full_after, $receipt->empty_before, $receipt->empty_after);
            }
        }

        $events = $events
            ->filter(fn ($event) => (! isset($filters['from']) || $event['date']->toDateString() >= $filters['from'])
                && (! isset($filters['to']) || $event['date']->toDateString() <= $filters['to']))
            ->sortByDesc(fn ($event) => $event['date']->timestamp)->values();
        if ($request->routeIs('products.history.print')) {
            return response()->view('catalog.product-history-print', compact('product', 'events', 'filters'))
                ->header('Cache-Control', 'private, no-store');
        }
        $page = LengthAwarePaginator::resolveCurrentPage();
        $history = new LengthAwarePaginator($events->forPage($page, 50)->values(), $events->count(), 50, $page,
            ['path' => $request->url(), 'query' => $filters]);

        return view('catalog.product-history', compact('product', 'history', 'filters'));
    }

    public function stockReport(Request $request, InventoryBalances $balances, StockReportPdf $pdf)
    {
        $generatedAt = now();
        $canViewInvestment = $request->user()->canViewSalesProfit();
        [$rows, $standDetails] = DB::transaction(function () use ($balances) {
            $products = Product::withTrashed()->orderBy('brand')->orderBy('weight_kg')->get()
                ->filter(fn (Product $product) => ! $product->trashed()
                    || $product->quantity > 0 || $product->empty_quantity > 0 || $product->damaged_quantity > 0);
            $stocks = ProductStandStock::with('location')->whereIn('product_id', $products->pluck('id'))->get();
            $stocksByProduct = $stocks->groupBy('product_id');

            $rows = $products->map(function (Product $product) use ($balances, $stocksByProduct) {
                $atStands = $stocksByProduct->get($product->id, collect());

                return [
                    'product' => $product->label.($product->trashed() ? ' (arquivado)' : ''),
                    'warehouse_full' => $balances->centralQuantity($product),
                    'warehouse_damaged' => $product->damaged_quantity,
                    'warehouse_empty' => $balances->centralEmptyQuantity($product),
                    'stands_full' => (int) $atStands->sum('quantity'),
                    'stands_empty' => (int) $atStands->sum('empty_quantity'),
                    'supplier_empty' => $balances->atSupplierQuantity($product),
                    'in_transit' => $balances->inTransitQuantity($product),
                    'company_total' => $product->quantity + $product->empty_quantity,
                    'investment_cents' => (int) round((float) $product->purchase_price * 100) * $product->quantity,
                ];
            })->values();

            $standDetails = $stocks->filter(fn (ProductStandStock $stock) =>
                $stock->quantity > 0 || $stock->empty_quantity > 0 || $stock->damaged_quantity > 0 || $stock->debt_quantity > 0)
                ->map(fn (ProductStandStock $stock) => [
                    'location' => $stock->location?->display_name ?? 'Local removido',
                    'product' => $products->firstWhere('id', $stock->product_id)?->label ?? 'Produto removido',
                    'full' => $stock->quantity,
                    'damaged' => $stock->damaged_quantity,
                    'empty' => $stock->empty_quantity,
                    'debt' => $stock->debt_quantity,
                ])->sortBy(fn (array $row) => $row['location'].'|'.$row['product'])->values();

            return [$rows, $standDetails];
        });

        return response($pdf->render($rows, $standDetails, $generatedAt, $canViewInvestment), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="relatorio-estoque-'.$generatedAt->format('Y-m-d-His').'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function storeProduct(Request $request)
    {
        $data = $request->validate([
            'brand' => ['required', 'string', 'max:100'],
            'weight_kg' => ['required', 'integer', 'min:1', 'max:999'],
            'description' => ['nullable', 'string', 'max:1000'],
            'full_quantity' => ['required_without:quantity', 'integer', 'min:0', 'max:1000000000'],
            'empty_quantity' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'quantity' => ['required_without:full_quantity', 'integer', 'min:0', 'max:1000000000'],
            'has_gas' => ['prohibited'],
            'minimum_stock' => ['prohibited'],
            'damaged_quantity' => ['prohibited'],
            'purchase_price' => ['required', 'numeric', 'min:0'],
            'reseller_price' => ['nullable', 'numeric', 'min:0'],
            'unit_price' => ['nullable', 'numeric', 'min:0'],
            'unit_no_exchange_price' => ['nullable', 'numeric', 'min:0'],
            'allow_model_exchange' => ['sometimes', 'boolean'],
            'empty_unit_price' => ['prohibited'],
        ]);
        $fullQuantity = (int) ($data['full_quantity'] ?? $data['quantity'] ?? 0);
        $emptyQuantity = (int) ($data['empty_quantity'] ?? 0);
        if (Product::withTrashed()->where('brand', $data['brand'])->where('weight_kg', $data['weight_kg'])->exists()) {
            throw ValidationException::withMessages(['brand' => 'Esta marca e peso já estão registados, ativos ou no histórico. Edite os produtos existentes.']);
        }

        DB::transaction(function () use ($data, $request, $fullQuantity, $emptyQuantity) {
            $product = Product::create([
                'brand' => $data['brand'], 'weight_kg' => $data['weight_kg'],
                'description' => $data['description'] ?? null,
                'quantity' => 0, 'empty_quantity' => 0, 'damaged_quantity' => 0,
                'purchase_price' => $data['purchase_price'],
                'reseller_price' => $data['reseller_price'] ?? 0,
                'unit_price' => $data['unit_price'] ?? 0,
                'unit_no_exchange_price' => $data['unit_no_exchange_price'] ?? 0,
                'allow_model_exchange' => (bool) ($data['allow_model_exchange'] ?? false),
            ]);
            if ($fullQuantity > 0) $this->recordStockEntry($product, $fullQuantity, 'full', 'initial', 'Estoque inicial', $request->user()->id);
            if ($emptyQuantity > 0) $this->recordStockEntry($product, $emptyQuantity, 'empty', 'initial', 'Estoque inicial vazio', $request->user()->id);
        });

        return redirect()->route('products.index')->with('success', 'Produto cadastrado com saldos de botijas com gás e vazias.');
    }

    public function editProduct(Product $product)
    {
        return view('catalog.edit-product', compact('product'));
    }

    public function updateProduct(Request $request, Product $product)
    {
        $data = $request->validate([
            'brand' => ['required', 'string', 'max:100'],
            'weight_kg' => ['required', 'integer', 'min:1', 'max:999'],
            'description' => ['nullable', 'string', 'max:1000'],
            'minimum_stock' => ['prohibited'],
            'purchase_price' => ['required', 'numeric', 'min:0'],
            'reseller_price' => ['nullable', 'numeric', 'min:0'],
            'unit_price' => ['nullable', 'numeric', 'min:0'],
            'unit_no_exchange_price' => ['nullable', 'numeric', 'min:0'],
            'allow_model_exchange' => ['sometimes', 'boolean'],
        ]);
        DB::transaction(function () use ($product, $data) {
            $product = Product::withTrashed()->whereKey($product->id)->lockForUpdate()->firstOrFail();
            if (Product::withTrashed()->where('brand', $data['brand'])->where('weight_kg', $data['weight_kg'])
                ->where('id', '!=', $product->id)->exists()) {
                throw ValidationException::withMessages(['brand' => 'Esta marca e peso já pertencem a outro produto, ativo ou arquivado.']);
            }
            $product->update([
                ...$data,
                'reseller_price' => $data['reseller_price'] ?? 0,
                'unit_price' => $data['unit_price'] ?? 0,
                'unit_no_exchange_price' => $data['unit_no_exchange_price'] ?? $product->unit_no_exchange_price,
                'allow_model_exchange' => (bool) ($data['allow_model_exchange'] ?? $product->allow_model_exchange),
            ]);
        });
        return redirect()->route('products.index')->with('success', 'Produto atualizado.');
    }

    public function addProductStock(Request $request, Product $product)
    {
        $data = $request->validate([
            'quantity_added' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'stock_kind' => ['nullable', Rule::in(['full', 'empty'])],
            'damaged_quantity_added' => ['prohibited'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        DB::transaction(fn () => $this->recordStockEntry(
            $product, (int) $data['quantity_added'], $data['stock_kind'] ?? 'full', 'addition', $data['note'] ?? null, $request->user()->id
        ));
        return back()->with('success', 'Quantidade adicionada ao estoque.');
    }

    public function correctProductStock(Request $request, Product $product, InventoryBalances $balances)
    {
        $data = $request->validate([
            'stock_kind' => ['required', Rule::in(['full', 'empty'])],
            'quantity_removed' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);

        DB::transaction(function () use ($request, $product, $balances, $data) {
            $product = $balances->lockProduct($product->id);
            $empty = $data['stock_kind'] === 'empty';
            $available = $empty ? $balances->centralEmptyQuantity($product) : $balances->centralQuantity($product);
            $quantity = (int) $data['quantity_removed'];
            if ($available < $quantity) {
                throw ValidationException::withMessages(['quantity_removed' => 'A correção excede as botijas disponíveis no armazém central. Verifique vendas, alocações, avarias e encomendas antes de corrigir.']);
            }
            $column = $empty ? 'empty_quantity' : 'quantity';
            $before = (int) $product->{$column};
            $product->decrement($column, $quantity);
            ProductStockEntry::create([
                'product_id' => $product->id,
                'created_by_user_id' => $request->user()->id,
                'quantity_added' => 0,
                'quantity_removed' => $quantity,
                'damaged_quantity_added' => 0,
                'quantity_before' => $before,
                'quantity_after' => $before - $quantity,
                'source' => 'correction',
                'stock_kind' => $data['stock_kind'],
                'note' => trim($data['reason']),
            ]);
        });

        return redirect()->route('products.index')->with('success', 'Excesso de estoque corrigido. O lançamento original e o motivo da correção permanecem no histórico.');
    }

    private function recordStockEntry(Product $product, int $quantity, string $stockKind, string $source, ?string $note, int $userId): void
    {
        $column = $stockKind === 'empty' ? 'empty_quantity' : 'quantity';
        $updated = Product::whereKey($product->id)->where($column, '<=', 1000000000 - $quantity)->increment($column, $quantity);
        if ($updated !== 1) {
            throw ValidationException::withMessages(['quantity_added' => 'Não foi possível adicionar esta quantidade. Verifique o saldo e tente novamente.']);
        }
        $after = Product::whereKey($product->id)->value($column);
        ProductStockEntry::create([
            'product_id' => $product->id,
            'created_by_user_id' => $userId,
            'quantity_added' => $quantity,
            'damaged_quantity_added' => 0,
            'quantity_before' => $after - $quantity,
            'quantity_after' => $after,
            'source' => $source,
            'stock_kind' => $stockKind,
            'note' => $note,
        ]);
    }

    public function destroyProduct(Product $product)
    {
        DB::transaction(function () use ($product) {
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            if ($product->stockEntries()->exists()) {
                throw ValidationException::withMessages(['product' => 'Este produto tem histórico de movimentos de estoque e não pode ser apagado.']);
            }
            if ($product->quantity > 0 || $product->empty_quantity > 0) {
                throw ValidationException::withMessages(['product' => 'Este produto ainda tem botijas em estoque e não pode ser apagado.']);
            }
            $product->delete();
        });
        return back()->with('success', 'Produto arquivado no histórico.');
    }

    public function restoreProduct(int $product)
    {
        Product::onlyTrashed()->findOrFail($product)->restore();
        return back()->with('success', 'Produto restaurado.');
    }

    public function locations()
    {
        $locations = Location::where('is_sales_point', true)->where('kind', 'physical')->orderBy('name')->get();
        $stockByLocation = ProductStandStock::whereIn('location_id', $locations->pluck('id'))
            ->selectRaw('location_id, SUM(quantity) as full_total, SUM(empty_quantity) as empty_total, SUM(damaged_quantity) as damaged_total, SUM(debt_quantity) as debt_total')
            ->groupBy('location_id')->get()->keyBy('location_id');

        return view('catalog.locations', [
            'locations' => $locations,
            'stockByLocation' => $stockByLocation,
        ]);
    }

    public function storeLocation(Request $request)
    {
        if (is_string($request->input('name'))) $request->merge(['name' => trim($request->input('name'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', 'unique:locations,name'],
            'kind' => ['sometimes', Rule::in(['physical'])],
            'plate' => ['prohibited'],
        ]);
        Location::create([
            'name' => $data['name'], 'kind' => 'physical', 'is_sales_point' => true,
        ]);
        return back()->with('success', 'Local de venda cadastrado.');
    }

    public function updateLocation(Request $request, Location $location)
    {
        abort_unless($location->kind === 'physical' && $location->is_sales_point, 404);
        if (is_string($request->input('name'))) $request->merge(['name' => trim($request->input('name'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('locations', 'name')->ignore($location->id)],
        ]);
        $location->update(['name' => $data['name']]);

        return redirect()->route('locations.index')->with('success', 'Nome do local atualizado.');
    }

    public function updateLocationStatus(Location $location)
    {
        abort_unless($location->kind === 'physical' && $location->is_sales_point, 404);
        $isActive = DB::transaction(function () use ($location) {
            $location = Location::whereKey($location->id)->lockForUpdate()->firstOrFail();
            if ($location->is_active) {
                $hasPendingCylinders = ProductStandStock::where('location_id', $location->id)
                    ->where(fn ($query) => $query->where('quantity', '>', 0)
                        ->orWhere('empty_quantity', '>', 0)
                        ->orWhere('damaged_quantity', '>', 0)
                        ->orWhere('debt_quantity', '>', 0))
                    ->exists();
                if ($hasPendingCylinders) {
                    throw ValidationException::withMessages(['location_status' => 'Não é possível desativar este local: existem botijas por regularizar. Faça o fecho ou a devolução antes de desativar.']);
                }
            }
            $location->update(['is_active' => ! $location->is_active]);

            return $location->is_active;
        });

        return redirect()->route('locations.index')->with('success', $isActive
            ? 'Local ativado e disponível para novas operações.'
            : 'Local desativado. O histórico foi mantido.');
    }
}
