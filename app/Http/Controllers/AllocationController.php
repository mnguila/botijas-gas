<?php

namespace App\Http\Controllers;

use App\Models\DailyStandClosure;
use App\Models\AllocationDispatch;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductAllocation;
use App\Models\ProductStandStock;
use App\Models\ProductSale;
use App\Services\InventoryBalances;
use App\Services\PendingStandClosures;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AllocationController extends Controller
{
    public function index(InventoryBalances $balances)
    {
        $products = Product::orderBy('brand')->orderBy('weight_kg')->get();
        $allocatableProducts = $products->filter(fn (Product $product) => $product->isReadyForSale())->values();
        $stands = Location::where('is_sales_point', true)->where('kind', 'physical')->orderBy('name')->get();
        $activeStands = $stands->where('is_active', true);
        $stockRows = ProductStandStock::all();
        $standStock = $stockRows->groupBy('product_id')->map(fn ($balances) => $balances->pluck('quantity', 'location_id'));
        $standDamaged = $stockRows->groupBy('product_id')->map(fn ($balances) => $balances->pluck('damaged_quantity', 'location_id'));
        $standCurrent = $stockRows->groupBy('location_id')->map(fn ($rows) => $rows->mapWithKeys(
            fn (ProductStandStock $stock) => [$stock->product_id => max(0, $stock->available_quantity)]
        ));
        $centralStock = $products->mapWithKeys(fn (Product $product) => [$product->id => $balances->centralQuantity($product)]);
        $centralDamaged = $products->mapWithKeys(fn (Product $product) => [$product->id => $product->damaged_quantity]);
        $inTransitStock = $products->mapWithKeys(fn (Product $product) => [$product->id => $balances->inTransitQuantity($product)]);
        $centralTotal = $centralStock->sum();
        $inTransitTotal = $inTransitStock->sum();
        $standTotals = $stands->mapWithKeys(fn (Location $stand) => [
            $stand->id => $products->sum(fn (Product $product) => (int) ($standStock->get($product->id)?->get($stand->id) ?? 0) - (int) ($standDamaged->get($product->id)?->get($stand->id) ?? 0)),
        ]);
        $overallTotal = $products->sum('quantity') - $centralDamaged->sum() - $products->sum(fn (Product $product) => $standDamaged->get($product->id)?->sum() ?? 0);
        $allocationStands = Location::whereIn('id', ProductAllocation::select('location_id'))->orderBy('name')->paginate(10);
        $allocationsByStand = ProductAllocation::with(['product', 'location', 'createdBy', 'dispatch', 'cancelledBy', 'revisions.changedBy', 'revisions.oldProduct', 'revisions.newProduct', 'revisions.oldLocation', 'revisions.newLocation'])
            ->whereIn('location_id', $allocationStands->pluck('id'))->latest('id')->get()->groupBy('location_id');

        return view('allocations.index', compact('products', 'allocatableProducts', 'stands', 'activeStands', 'standStock', 'standDamaged', 'standCurrent', 'centralStock', 'centralDamaged', 'inTransitStock', 'centralTotal', 'inTransitTotal', 'standTotals', 'overallTotal', 'allocationStands', 'allocationsByStand'));
    }

    public function store(Request $request, InventoryBalances $balances, PendingStandClosures $pendingClosures)
    {
        $plate = $request->input('truck_plate');
        $driver = $request->input('driver_name');
        $request->merge([
            'truck_plate' => is_string($plate) ? mb_strtoupper(trim($plate)) : $plate,
            'driver_name' => is_string($driver) ? trim($driver) : $driver,
        ]);
        if ($request->exists('stand_allocations')) {
            $grouped = $request->validate([
                'stand_allocations' => ['required', 'array', 'min:1', 'max:40'],
                'stand_allocations.*.location_id' => ['required', 'integer', 'exists:locations,id'],
                'stand_allocations.*.quantities' => ['required', 'array'],
                'stand_allocations.*.quantities.*' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            ])['stand_allocations'];
            $lines = [];
            $usedStands = [];
            foreach ($grouped as $index => $stand) {
                $standId = (int) $stand['location_id'];
                if (isset($usedStands[$standId])) {
                    throw ValidationException::withMessages(["stand_allocations.{$index}.location_id" => 'Selecione cada banca apenas uma vez nesta viagem.']);
                }
                $usedStands[$standId] = true;
                $hasProducts = false;
                foreach ($stand['quantities'] as $productId => $quantity) {
                    if ($quantity === null || $quantity === '' || (int) $quantity === 0) continue;
                    $hasProducts = true;
                    $lines[] = ['product_id' => $productId, 'location_id' => $standId, 'quantity' => $quantity];
                }
                if (! $hasProducts) {
                    throw ValidationException::withMessages(["stand_allocations.{$index}.quantities" => 'Indique pelo menos uma quantidade para esta banca.']);
                }
            }
            if (count($lines) > 40) {
                throw ValidationException::withMessages(['stand_allocations' => 'A viagem aceita no máximo 40 combinações de banca e produto.']);
            }
            $request->merge(['lines' => $lines]);
        }
        $batch = $request->exists('lines');
        $data = $request->validate([
            'allocation_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'truck_plate' => [$batch ? 'required' : 'nullable', 'required_with:driver_name', 'string', 'max:30'],
            'driver_name' => [$batch ? 'required' : 'nullable', 'required_with:truck_plate', 'string', 'max:100'],
            'lines' => [$batch ? 'required' : 'prohibited', 'array', 'min:1', 'max:40'],
            'lines.*.product_id' => ['required', 'integer', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'lines.*.location_id' => ['required', 'integer', 'exists:locations,id'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'product_id' => [$batch ? 'prohibited' : 'required', 'integer', 'exists:products,id'],
            'location_id' => [$batch ? 'prohibited' : 'required', 'integer', 'exists:locations,id'],
            'quantity' => [$batch ? 'prohibited' : 'required', 'integer', 'min:1', 'max:1000000000'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $lines = $batch ? $data['lines'] : [[
            'product_id' => $data['product_id'], 'location_id' => $data['location_id'], 'quantity' => $data['quantity'],
        ]];
        $allocationDate = $data['allocation_date'] ?? today()->toDateString();

        DB::transaction(function () use ($data, $lines, $batch, $request, $balances, $pendingClosures, $allocationDate) {
            $products = collect($lines)->pluck('product_id')->unique()->sort()->mapWithKeys(
                fn ($id) => [(int) $id => $balances->lockProduct((int) $id)]
            );
            $requested = collect($lines)->groupBy('product_id')->map(fn ($rows) => $rows->sum('quantity'));
            foreach ($products as $productId => $product) {
                $field = $batch ? 'lines' : 'product_id';
                if (! $product->isReadyForSale()) {
                    throw ValidationException::withMessages([$field => "Defina o custo do fornecedor e os preços de revendedor e por unidade de {$product->label} antes de alocar."]);
                }
                $available = $balances->centralQuantity($product);
                if ($available < $requested[$productId]) {
                    throw ValidationException::withMessages([$batch ? 'lines' : 'quantity' => "Estoque central insuficiente de {$product->label}. Disponível: {$available}."]);
                }
            }

            $stands = [];
            foreach ($lines as $index => $line) {
                $locationId = (int) $line['location_id'];
                if (isset($stands[$locationId])) continue;
                $stand = Location::whereKey($locationId)->where('is_sales_point', true)
                    ->where('kind', 'physical')->where('is_active', true)->lockForUpdate()->first();
                if (! $stand) throw ValidationException::withMessages([$batch ? "lines.{$index}.location_id" : 'location_id' => 'Escolha uma banca ou posto físico ativo.']);
                $pending = $pendingClosures->firstForLocationBefore($stand->id, $allocationDate);
                if ($pending) {
                    $day = Carbon::parse($pending->business_date)->format('d/m/Y');
                    throw ValidationException::withMessages([$batch ? "lines.{$index}.location_id" : 'location_id' => "Feche primeiro {$stand->name} no dia {$day} antes de alocar novas botijas."]);
                }
                if (DailyStandClosure::where('location_id', $stand->id)->whereDate('business_date', '>=', $allocationDate)->whereNull('cancelled_at')->exists()) {
                    throw ValidationException::withMessages([$batch ? "lines.{$index}.location_id" : 'location_id' => 'A banca já tem um fecho neste dia ou num dia posterior. Corrija os fechos antes de registar esta distribuição.']);
                }
                if (ProductAllocation::where('location_id', $stand->id)->whereNull('cancelled_at')
                    ->whereRaw('DATE(COALESCE(allocation_date, created_at)) > ?', [$allocationDate])->exists()) {
                    throw ValidationException::withMessages([$batch ? "lines.{$index}.location_id" : 'location_id' => 'Já existem distribuições posteriores para esta banca. Registe as distribuições por ordem de data.']);
                }
                if (ProductSale::where('channel', 'unit')->where('location_id', $stand->id)->whereNull('cancelled_at')
                    ->whereDate('sold_at', '>', $allocationDate)->exists()) {
                    throw ValidationException::withMessages([$batch ? "lines.{$index}.location_id" : 'location_id' => 'Já existem vendas posteriores nesta banca. Reconcilie esses movimentos antes de registar esta distribuição.']);
                }
                $stands[$locationId] = $stand;
            }

            $dispatch = isset($data['truck_plate']) ? AllocationDispatch::create([
                'truck_plate' => $data['truck_plate'], 'driver_name' => $data['driver_name'],
                'note' => $data['note'] ?? null, 'created_by_user_id' => $request->user()->id,
            ]) : null;
            foreach ($lines as $line) {
                $productId = (int) $line['product_id'];
                $locationId = (int) $line['location_id'];
                ProductStandStock::firstOrCreate(
                    ['product_id' => $productId, 'location_id' => $locationId], ['quantity' => 0]
                )->increment('quantity', (int) $line['quantity']);
                ProductAllocation::create([
                    'product_id' => $productId, 'location_id' => $locationId,
                    'quantity' => (int) $line['quantity'], 'allocation_date' => $allocationDate,
                    'allocation_dispatch_id' => $dispatch?->id,
                    'created_by_user_id' => $request->user()->id,
                    'note' => $data['note'] ?? null,
                ]);
            }
        });

        return back()->with('success', 'Viagem registada e botijas alocadas às bancas. O total de estoque não mudou.');
    }

    public function update(Request $request, ProductAllocation $allocation, InventoryBalances $balances)
    {
        abort_unless($request->user()->is_super_admin, 403);
        $data = $request->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'location_id' => ['required', 'integer', 'exists:locations,id'],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($request, $allocation, $balances, $data) {
            $entry = ProductAllocation::whereKey($allocation->id)->lockForUpdate()->firstOrFail();
            $this->assertCorrectable($entry);
            $newStand = Location::whereKey($data['location_id'])->where('kind', 'physical')
                ->where('is_sales_point', true)->where('is_active', true)->lockForUpdate()->first();
            if (! $newStand) throw ValidationException::withMessages(['location_id' => 'Escolha uma banca ou posto físico ativo.']);
            $this->assertNoLaterClosure($newStand->id, $entry);

            $products = collect([$entry->product_id, (int) $data['product_id']])->unique()->sort()
                ->mapWithKeys(fn ($id) => [$id => $balances->lockProduct((int) $id, true)]);
            $newProduct = $products[(int) $data['product_id']];
            if ($newProduct->trashed() || ! $newProduct->isReadyForSale()) {
                throw ValidationException::withMessages(['product_id' => 'Escolha um produto ativo com os preços de venda definidos.']);
            }
            $sameStock = $entry->product_id === (int) $data['product_id'] && $entry->location_id === $newStand->id;
            $oldStock = ProductStandStock::where('product_id', $entry->product_id)
                ->where('location_id', $entry->location_id)->lockForUpdate()->firstOrFail();
            $oldQuantity = (int) $entry->quantity;
            $newQuantity = (int) $data['quantity'];
            $toReturn = $sameStock ? max(0, $oldQuantity - $newQuantity) : $oldQuantity;
            if ($oldStock->available_quantity < $toReturn) {
                throw ValidationException::withMessages(['quantity' => 'Não é possível retirar esta quantidade da banca: parte das botijas já saiu do seu estoque.']);
            }
            $toSend = $sameStock ? max(0, $newQuantity - $oldQuantity) : $newQuantity;
            $centralAfterReturn = $balances->centralQuantity($newProduct)
                + ($entry->product_id === $newProduct->id ? $toReturn : 0);
            if ($centralAfterReturn < $toSend) {
                throw ValidationException::withMessages(['quantity' => "Estoque central insuficiente de {$newProduct->label}. Disponível após a correção: {$centralAfterReturn}."]);
            }
            if ($sameStock) {
                if ($toReturn > 0) $oldStock->decrement('quantity', $toReturn);
                if ($toSend > 0) $oldStock->increment('quantity', $toSend);
            } else {
                $oldStock->decrement('quantity', $oldQuantity);
                ProductStandStock::firstOrCreate(
                    ['product_id' => $newProduct->id, 'location_id' => $newStand->id], ['quantity' => 0]
                )->increment('quantity', $newQuantity);
            }
            $entry->revisions()->create([
                'changed_by_user_id' => $request->user()->id,
                'old_product_id' => $entry->product_id, 'new_product_id' => $newProduct->id,
                'old_location_id' => $entry->location_id, 'new_location_id' => $newStand->id,
                'old_quantity' => $oldQuantity, 'new_quantity' => $newQuantity,
                'reason' => trim($data['reason']),
            ]);
            $entry->update(['product_id' => $newProduct->id, 'location_id' => $newStand->id, 'quantity' => $newQuantity]);
        });

        return redirect()->route('allocations.index')->with('success', 'Alocação corrigida e saldos das bancas atualizados.');
    }

    public function cancel(Request $request, ProductAllocation $allocation, InventoryBalances $balances)
    {
        abort_unless($request->user()->is_super_admin, 403);
        $data = $request->validate(['cancellation_reason' => ['required', 'string', 'max:500']]);

        DB::transaction(function () use ($request, $allocation, $data, $balances) {
            $entry = ProductAllocation::whereKey($allocation->id)->lockForUpdate()->firstOrFail();
            $this->assertCorrectable($entry);
            $balances->lockProduct($entry->product_id, true);
            $stock = ProductStandStock::where('product_id', $entry->product_id)
                ->where('location_id', $entry->location_id)->lockForUpdate()->firstOrFail();
            if ($stock->available_quantity < $entry->quantity) {
                throw ValidationException::withMessages(['cancellation_reason' => 'Não é possível cancelar: parte das botijas já saiu do estoque da banca.']);
            }
            $stock->decrement('quantity', $entry->quantity);
            $entry->update([
                'cancelled_at' => now(), 'cancelled_by_user_id' => $request->user()->id,
                'cancellation_reason' => trim($data['cancellation_reason']),
            ]);
        });

        return redirect()->route('allocations.index')->with('success', 'Alocação cancelada. As botijas voltaram ao estoque central.');
    }

    public function cancelStand(Request $request, Location $location, InventoryBalances $balances)
    {
        abort_unless($request->user()->is_super_admin, 403);
        abort_unless($location->kind === 'physical' && $location->is_sales_point, 404);
        $data = $request->validate(['cancellation_reason' => ['required', 'string', 'max:500']]);

        DB::transaction(function () use ($request, $location, $balances, $data) {
            Location::whereKey($location->id)->lockForUpdate()->firstOrFail();
            $entries = ProductAllocation::where('location_id', $location->id)->whereNull('cancelled_at')
                ->orderBy('id')->lockForUpdate()->get();
            if ($entries->isEmpty()) {
                throw ValidationException::withMessages(['cancellation_reason' => 'Esta banca não tem alocações ativas para cancelar.']);
            }
            foreach ($entries as $entry) $this->assertCorrectable($entry);
            $quantities = $entries->groupBy('product_id')->map(fn ($rows) => $rows->sum('quantity'));
            foreach ($quantities->keys()->sort() as $productId) $balances->lockProduct((int) $productId, true);
            $stocks = ProductStandStock::where('location_id', $location->id)
                ->whereIn('product_id', $quantities->keys())->orderBy('product_id')->lockForUpdate()->get()->keyBy('product_id');
            foreach ($quantities as $productId => $quantity) {
                $stock = $stocks->get($productId);
                if (! $stock || $stock->available_quantity < $quantity) {
                    throw ValidationException::withMessages(['cancellation_reason' => 'Não é possível cancelar todas: parte das botijas já saiu do estoque da banca.']);
                }
            }
            foreach ($quantities as $productId => $quantity) $stocks[$productId]->decrement('quantity', $quantity);
            foreach ($entries as $entry) {
                $entry->update([
                    'cancelled_at' => now(), 'cancelled_by_user_id' => $request->user()->id,
                    'cancellation_reason' => trim($data['cancellation_reason']),
                ]);
            }
        });

        return redirect()->route('allocations.index')->with('success', 'Alocações da banca canceladas. As botijas voltaram ao estoque central.');
    }

    private function assertCorrectable(ProductAllocation $entry): void
    {
        abort_if($entry->cancelled_at !== null, 409, 'Esta alocação já foi cancelada.');
        $this->assertNoLaterClosure($entry->location_id, $entry);
        if (ProductSale::where('channel', 'unit')->where('location_id', $entry->location_id)
            ->where('product_id', $entry->product_id)->whereNull('cancelled_at')
            ->whereDate('sold_at', '>=', $entry->allocation_date?->toDateString() ?? $entry->created_at->toDateString())->exists()) {
            throw ValidationException::withMessages(['quantity' => 'Esta alocação já foi seguida de uma venda nesta banca. Cancele ou reconcilie a venda antes de corrigir a alocação.']);
        }
    }

    private function assertNoLaterClosure(int $locationId, ProductAllocation $entry): void
    {
        if (DailyStandClosure::where('location_id', $locationId)
            ->whereDate('business_date', '>=', $entry->allocation_date?->toDateString() ?? $entry->created_at->toDateString())
            ->whereNull('cancelled_at')->exists()) {
            throw ValidationException::withMessages(['quantity' => 'Esta banca já tem um fecho diário que depende deste período. Cancele ou reconcilie o fecho antes de corrigir a alocação.']);
        }
    }
}
