<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\StockDamageEvent;
use App\Services\InventoryBalances;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StockDamageController extends Controller
{
    public function index(Request $request, InventoryBalances $balances)
    {
        $products = Product::orderBy('brand')->orderBy('weight_kg')->get();
        $replaceableOccurrences = StockDamageEvent::whereIn('product_id', $products->pluck('id'))
            ->whereIn('kind', ['detected', 'receipt', 'exchange', 'refund'])
            ->whereNull('cancelled_at')
            ->withSum('replacements', 'quantity')
            ->orderBy('created_at')->orderBy('id')->get()
            ->filter(fn (StockDamageEvent $event) => $event->quantity > (int) ($event->replacements_sum_quantity ?? 0));

        return view('damages.index', [
            'products' => $products,
            'centralDamaged' => $products->sum('damaged_quantity'),
            'damageBalances' => $products->filter(fn (Product $product) => $product->damaged_quantity > 0),
            'replaceableOccurrences' => $replaceableOccurrences,
            'centralAvailable' => $products->mapWithKeys(fn (Product $product) => [
                $product->id => $balances->centralQuantity($product),
            ]),
            'unlinkedReplacementProducts' => StockDamageEvent::where('kind', 'supplier_replacement')->whereNull('source_damage_event_id')
                ->pluck('product_id')->unique(),
            'events' => StockDamageEvent::with(['product', 'location', 'receivedLocation', 'saleItem', 'createdBy', 'cancelledBy', 'sourceDamage', 'revisions.changedBy', 'revisions.oldProduct', 'revisions.newProduct'])
                ->withSum('replacements', 'quantity')
                ->orderByDesc('created_at')->orderByDesc('id')->paginate(30),
        ]);
    }

    public function store(Request $request, InventoryBalances $balances)
    {
        if (is_string($request->input('reason'))) $request->merge(['reason' => trim($request->input('reason'))]);
        $data = $request->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'location_id' => ['prohibited'],
            'source' => ['prohibited'],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($request, $data, $balances) {
            $product = $balances->lockProduct((int) $data['product_id']);
            if ($balances->centralQuantity($product) < $data['quantity']) {
                throw ValidationException::withMessages(['quantity' => 'Não há botijas disponíveis suficientes no armazém central.']);
            }
            $product->increment('damaged_quantity', (int) $data['quantity']);
            StockDamageEvent::create([
                'product_id' => $product->id, 'location_id' => null,
                'kind' => 'detected', 'quantity' => (int) $data['quantity'],
                'reason' => $data['reason'], 'created_by_user_id' => $request->user()->id,
            ]);
        });

        return redirect()->route('damages.index')->with('success', 'Avaria registada no armazém central. As botijas deixaram de estar disponíveis para venda.');
    }

    public function replace(Request $request, StockDamageEvent $damage, InventoryBalances $balances)
    {
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'replacement_date' => ['required', 'date', 'before_or_equal:today'],
            'supplier_name' => ['nullable', 'string', 'max:150'],
            'reference' => ['nullable', 'string', 'max:150'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($request, $damage, $data, $balances) {
            $source = StockDamageEvent::whereKey($damage->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($source->kind, ['detected', 'receipt', 'exchange', 'refund'], true), 403);
            abort_if($source->cancelled_at !== null, 409, 'Esta ocorrência foi cancelada.');
            $product = $balances->lockProduct($source->product_id);
            $this->assertNoUnlinkedReplacement($product->id);
            $remaining = $source->quantity - (int) $source->replacements()->sum('quantity');
            if ($remaining < (int) $data['quantity']) {
                throw ValidationException::withMessages(['quantity' => 'A quantidade excede as botijas pendentes desta ocorrência.']);
            }
            if ($product->damaged_quantity < (int) $data['quantity']) {
                throw ValidationException::withMessages(['quantity' => 'A quantidade excede as botijas avariadas deste produto.']);
            }
            $product->decrement('damaged_quantity', (int) $data['quantity']);
            StockDamageEvent::create([
                'product_id' => $product->id,
                'source_damage_event_id' => $source->id,
                'kind' => 'supplier_replacement',
                'quantity' => (int) $data['quantity'],
                'replacement_date' => $data['replacement_date'],
                'supplier_name' => $data['supplier_name'] ?? null,
                'reference' => $data['reference'] ?? null,
                'reason' => trim($data['note'] ?? '') ?: 'Troca de botijas avariadas pelo fornecedor',
                'created_by_user_id' => $request->user()->id,
            ]);
        });

        return redirect()->route('damages.index')->with('success', 'Troca do fornecedor registada. As botijas voltaram ao estoque disponível do armazém central.');
    }

    public function cancel(Request $request, StockDamageEvent $damage, InventoryBalances $balances)
    {
        if (is_string($request->input('cancellation_reason'))) {
            $request->merge(['cancellation_reason' => trim($request->input('cancellation_reason'))]);
        }
        $data = $request->validate([
            'cancellation_reason' => ['required', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($request, $damage, $data, $balances) {
            $event = StockDamageEvent::whereKey($damage->id)->lockForUpdate()->firstOrFail();
            $this->assertCorrectable($event);
            $product = $balances->lockProduct($event->product_id, true);
            $this->assertNoUnlinkedReplacement($product->id);
            abort_if($event->replacements()->exists(), 409, 'Esta ocorrência já tem trocas do fornecedor e não pode ser cancelada.');
            if ($product->damaged_quantity < $event->quantity) {
                throw ValidationException::withMessages(['cancellation_reason' => 'Não é possível cancelar: o saldo avariado já foi alterado.']);
            }
            $product->decrement('damaged_quantity', $event->quantity);
            $event->update([
                'cancelled_at' => now(), 'cancelled_by_user_id' => $request->user()->id,
                'cancellation_reason' => $data['cancellation_reason'],
            ]);
        });

        return redirect()->route('damages.index')->with('success', 'Registo de avaria cancelado. A quantidade voltou ao estoque disponível do armazém central.');
    }

    private function assertCorrectable(StockDamageEvent $event): void
    {
        abort_unless($event->kind === 'detected' && $event->product_sale_id === null, 403);
        abort_if($event->cancelled_at !== null, 409, 'Este registo de avaria já foi cancelado.');
    }

    private function assertNoUnlinkedReplacement(int $productId): void
    {
        abort_if(StockDamageEvent::where('product_id', $productId)->where('kind', 'supplier_replacement')
            ->whereNull('source_damage_event_id')->exists(), 409,
            'Existem trocas anteriores deste produto sem ocorrência associada. É necessário reconciliar o histórico antes de continuar.');
    }
}
