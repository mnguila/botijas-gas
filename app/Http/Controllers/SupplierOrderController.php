<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderItem;
use App\Services\InventoryBalances;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SupplierOrderController extends Controller
{
    public function index(Request $request, InventoryBalances $balances)
    {
        $canRequest = $request->user()->hasPermission('supplier-orders.request');
        $products = $canRequest
            ? Product::orderBy('brand')->orderBy('weight_kg')->get()
                ->map(fn (Product $product) => ['product' => $product, 'available' => $balances->centralEmptyQuantity($product)])
                ->filter(fn (array $row) => $row['available'] > 0)->values()
            : collect();
        $orders = SupplierOrder::with(['createdBy', 'items'])
            ->whereIn('status', ['draft', 'sent', 'partial'])->latest()->paginate(20);
        $openCount = SupplierOrder::whereIn('status', ['draft', 'sent', 'partial'])->count();
        $pending = SupplierOrderItem::whereHas('order', fn ($query) => $query->whereIn('status', ['sent', 'partial']))
            ->selectRaw('COALESCE(SUM(quantity - received_quantity), 0) as pending')->value('pending');

        return view('supplier-orders.index', compact('products', 'orders', 'pending', 'openCount', 'canRequest'));
    }

    public function history(Request $request)
    {
        $status = $request->validate([
            'status' => ['nullable', Rule::in(['draft', 'sent', 'partial', 'received', 'cancelled'])],
        ])['status'] ?? null;
        $orders = SupplierOrder::with(['createdBy', 'items.product'])
            ->when($status, fn ($query) => $query->where('status', $status))
            ->latest()->paginate(20)->withQueryString();

        return view('supplier-orders.history', compact('orders', 'status'));
    }

    public function store(Request $request, InventoryBalances $balances)
    {
        $data = $request->validate([
            'quantities' => ['required', 'array'],
            'quantities.*' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
        ]);
        $quantities = collect($data['quantities'])->filter(fn ($quantity) => (int) $quantity > 0);
        if ($quantities->isEmpty()) {
            throw ValidationException::withMessages(['quantities' => 'Indique a quantidade de pelo menos um produto.']);
        }
        $ids = $quantities->keys();
        if ($ids->count() !== Product::whereIn('id', $ids)->count()) {
            throw ValidationException::withMessages(['quantities' => 'Foi indicado um produto inexistente ou arquivado.']);
        }

        $order = DB::transaction(function () use ($request, $quantities, $balances) {
            foreach ($quantities->keys()->sort() as $productId) {
                $product = $balances->lockProduct((int) $productId);
                if ($balances->centralEmptyQuantity($product) < (int) $quantities[$productId]) {
                    throw ValidationException::withMessages(['quantities.'.$productId => "Não há botijas vazias suficientes no armazém para {$product->label}."]);
                }
            }
            $order = SupplierOrder::create([
                'status' => 'sent', 'sent_at' => now(), 'sent_by_user_id' => $request->user()->id,
                'created_by_user_id' => $request->user()->id,
            ]);
            foreach ($quantities as $productId => $quantity) {
                $order->items()->create(['product_id' => (int) $productId, 'quantity' => (int) $quantity, 'received_quantity' => 0]);
            }

            return $order;
        });

        return redirect()->route('supplier-orders.show', $order)->with('success', 'Encomenda criada e pronta para receção. As vazias foram retiradas do saldo disponível do armazém.');
    }

    public function show(Request $request, SupplierOrder $order)
    {
        $order->load(['createdBy', 'sentBy', 'cancelledBy', 'items.product', 'items.receipts.createdBy']);
        $canWarehouse = $request->user()->hasPermission('supplier-orders.warehouse');
        $canCancel = $request->user()->hasPermission('supplier-orders.request')
            && ($request->user()->is_super_admin || $order->created_by_user_id === $request->user()->id)
            && in_array($order->status, ['draft', 'sent'], true)
            && $order->items->every(fn ($item) => $item->received_quantity === 0);

        return view('supplier-orders.show', compact('order', 'canWarehouse', 'canCancel'));
    }

    public function print(SupplierOrder $order)
    {
        abort_unless($order->status === 'received', 409, 'A nota de encomenda só pode ser impressa após a receção completa.');
        $order->load(['createdBy', 'items.product', 'items.receipts']);

        return response()->view('supplier-orders.print', compact('order'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function receive(Request $request, SupplierOrder $order, SupplierOrderItem $item, InventoryBalances $balances)
    {
        if (is_string($request->input('supplier_guide_reference'))) {
            $request->merge(['supplier_guide_reference' => trim($request->input('supplier_guide_reference'))]);
        }
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'receipt_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'supplier_guide_reference' => ['required', 'string', 'max:100'],
        ]);
        DB::transaction(function () use ($request, $order, $item, $data, $balances) {
            $order = SupplierOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! in_array($order->status, ['draft', 'sent', 'partial'], true)) {
                throw ValidationException::withMessages(['quantity' => 'Esta encomenda não tem botijas pendentes de receção.']);
            }
            if ($order->status === 'draft') {
                foreach ($order->items()->orderBy('product_id')->get() as $pendingItem) {
                    $pendingProduct = $balances->lockProduct($pendingItem->product_id, true);
                    if ($balances->centralEmptyQuantity($pendingProduct) < $pendingItem->quantity) {
                        throw ValidationException::withMessages(['quantity' => "Não há botijas vazias suficientes no armazém para {$pendingProduct->label}."]);
                    }
                }
                $order->update(['status' => 'sent', 'sent_at' => now(), 'sent_by_user_id' => $request->user()->id]);
            }
            $item = $order->items()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $quantity = (int) $data['quantity'];
            if ($quantity > $item->quantity - $item->received_quantity) {
                throw ValidationException::withMessages(['quantity' => 'A quantidade excede as botijas pendentes deste produto.']);
            }
            $product = $balances->lockProduct($item->product_id, true);
            if ($product->quantity > 1000000000 - $quantity || $product->empty_quantity < $quantity) {
                throw ValidationException::withMessages(['quantity' => 'Não é possível atualizar os saldos deste produto.']);
            }
            $fullBefore = (int) $product->quantity;
            $emptyBefore = (int) $product->empty_quantity;
            $product->increment('quantity', $quantity);
            $product->decrement('empty_quantity', $quantity);
            $item->increment('received_quantity', $quantity);
            $item->receipts()->create([
                'quantity' => $quantity, 'supplier_guide_reference' => $data['supplier_guide_reference'],
                'created_by_user_id' => $request->user()->id,
                'received_at' => CarbonImmutable::parse($data['receipt_date'])->setTimeFrom(now()),
                'full_before' => $fullBefore, 'full_after' => $fullBefore + $quantity,
                'empty_before' => $emptyBefore, 'empty_after' => $emptyBefore - $quantity,
            ]);
            $hasPending = $order->items()->whereColumn('received_quantity', '<', 'quantity')->exists();
            $order->update(['status' => $hasPending ? 'partial' : 'received',
                'received_at' => $hasPending ? null : CarbonImmutable::parse($data['receipt_date'])->setTimeFrom(now())]);
        });

        return back()->with('success', 'Receção registada. As botijas recebidas entraram no estoque com gás do armazém central.');
    }

    public function cancel(Request $request, SupplierOrder $order)
    {
        if (is_string($request->input('cancellation_reason'))) {
            $request->merge(['cancellation_reason' => trim($request->input('cancellation_reason'))]);
        }
        $data = $request->validate(['cancellation_reason' => ['required', 'string', 'max:500']]);
        DB::transaction(function () use ($request, $order, $data) {
            $order = SupplierOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            abort_unless($request->user()->is_super_admin || $order->created_by_user_id === $request->user()->id, 403);
            if (! in_array($order->status, ['draft', 'sent'], true) || $order->items()->where('received_quantity', '>', 0)->exists()) {
                throw ValidationException::withMessages(['order' => 'Só é possível cancelar uma encomenda sem receções registadas.']);
            }
            $order->update(['status' => 'cancelled', 'cancelled_at' => now(),
                'cancelled_by_user_id' => $request->user()->id, 'cancellation_reason' => $data['cancellation_reason']]);
        });

        return redirect()->route('supplier-orders.index')->with('success', 'Encomenda cancelada. As botijas vazias voltaram ao saldo disponível do armazém.');
    }
}
