@extends('layouts.app')
@section('title', 'Encomenda #'.$order->id)
@section('content')
<a class="small-link" href="{{ route('supplier-orders.index') }}">← Encomendas ao fornecedor</a>
<div class="supplier-order-heading"><div><span class="section-eyebrow">Reposição de botijas</span><h2 class="page-title">Encomenda #{{ $order->id }}</h2><p class="page-subtitle">Criada em {{ $order->created_at->format('d/m/Y H:i') }}</p></div>
    <span class="supplier-status supplier-status-{{ $order->status }}">{{ ['draft' => 'Por receber', 'sent' => 'Por receber', 'partial' => 'Receção parcial', 'received' => 'Recebida', 'cancelled' => 'Cancelada'][$order->status] ?? $order->status }}</span></div>
@if($order->status === 'received' && auth()->user()->hasPermission('documents.print'))
    <a class="supplier-print-link" href="{{ route('supplier-orders.print', $order) }}" target="_blank" rel="noopener">Imprimir nota de encomenda</a>
@endif

<div class="supplier-summary">
    <article><span>Botijas da encomenda</span><strong>{{ number_format($order->items->sum('quantity'), 0, ',', '.') }}</strong><small>Vazias previstas para envio</small></article>
    <article><span>Recebidas com gás</span><strong>{{ number_format($order->items->sum('received_quantity'), 0, ',', '.') }}</strong><small>Já entraram no armazém</small></article>
    <article><span>Pendentes no fornecedor</span><strong>{{ number_format(in_array($order->status, ['draft', 'sent', 'partial']) ? $order->items->sum(fn ($item) => $item->quantity - $item->received_quantity) : 0, 0, ',', '.') }}</strong><small>Botijas ainda por receber</small></article>
</div>

<section class="panel">
    <h2>Produtos</h2>
    <div class="tablewrap"><table>
        <thead><tr><th>Produto</th><th class="num">Encomendadas</th><th class="num">Recebidas</th><th class="num">Pendentes</th>@if(in_array($order->status, ['draft', 'sent', 'partial']) && $canWarehouse)<th>Registar receção</th>@endif</tr></thead>
        <tbody>@foreach($order->items as $item)
            <tr><td><strong>{{ $item->product?->label ?? 'Produto removido' }}</strong></td><td class="num">{{ number_format($item->quantity, 0, ',', '.') }}</td><td class="num">{{ number_format($item->received_quantity, 0, ',', '.') }}</td><td class="num">{{ number_format($item->quantity - $item->received_quantity, 0, ',', '.') }}</td>
                @if(in_array($order->status, ['draft', 'sent', 'partial']) && $canWarehouse)<td>@if($item->quantity > $item->received_quantity)
                    <button type="button" class="smallbtn" data-supplier-receive-open data-item-id="{{ $item->id }}" data-product="{{ $item->product?->label ?? 'Produto removido' }}" data-max="{{ $item->quantity - $item->received_quantity }}" data-url="{{ route('supplier-orders.receive', [$order, $item]) }}">Receber</button>
                    @else<span class="muted">Concluído</span>@endif</td>@endif</tr>
        @endforeach</tbody>
    </table></div>
    @if($canCancel)
        <div class="supplier-order-footer-actions"><button type="button" class="danger" data-supplier-cancel-open>Cancelar encomenda</button></div>
    @endif
</section>

<section class="panel supplier-order-meta">
    <h2>Acompanhamento</h2>
    <p><strong>Criada:</strong> {{ $order->created_at->format('d/m/Y H:i') }} por {{ $order->createdBy?->name ?? 'Utilizador removido' }}</p>
    @if($order->supplier_name)<p><strong>Fornecedor:</strong> {{ $order->supplier_name }}</p>@endif
    @if($order->reference)<p><strong>Referência:</strong> {{ $order->reference }}</p>@endif
    @if($order->sent_at)<p><strong>Preparada para receção:</strong> {{ $order->sent_at->format('d/m/Y H:i') }} por {{ $order->sentBy?->name ?? 'Utilizador removido' }}</p>@endif
    @if($order->received_at)<p><strong>Concluída:</strong> {{ $order->received_at->format('d/m/Y') }}</p>@endif
    @if($order->cancelled_at)
        <p><strong>Cancelada:</strong> {{ $order->cancelled_at->format('d/m/Y H:i') }} por {{ $order->cancelledBy?->name ?? 'Utilizador não registado' }}</p>
        <p><strong>Motivo do cancelamento:</strong> {{ $order->cancellation_reason ?? 'Não registado anteriormente.' }}</p>
    @endif
    @if($order->note)<p><strong>Observação:</strong> {{ $order->note }}</p>@endif
    @if($order->items->flatMap->receipts->isNotEmpty())
        <h3>Receções registadas</h3>
        <div class="tablewrap"><table><thead><tr><th>Data</th><th>Produto</th><th class="num">Quantidade</th><th>Guia do fornecedor</th><th>Utilizador</th></tr></thead><tbody>
            @foreach($order->items->flatMap(fn ($item) => $item->receipts->map(fn ($receipt) => ['item' => $item, 'receipt' => $receipt]))->sortByDesc(fn ($row) => $row['receipt']->received_at) as $row)
            <tr><td>{{ $row['receipt']->received_at->format('d/m/Y') }}<small class="sale-date">Registada em {{ $row['receipt']->created_at->format('d/m/Y H:i') }}</small></td><td>{{ $row['item']->product?->label ?? 'Produto removido' }}</td><td class="num">{{ number_format($row['receipt']->quantity, 0, ',', '.') }}</td><td>{{ $row['receipt']->supplier_guide_reference ?? 'Não registada anteriormente' }}</td><td>{{ $row['receipt']->createdBy?->name ?? 'Utilizador removido' }}</td></tr>
            @endforeach
        </tbody></table></div>
    @endif
</section>
@if($canWarehouse && in_array($order->status, ['draft', 'sent', 'partial']))
<dialog class="damage-dialog supplier-receive-dialog" id="supplier-receive-dialog" aria-labelledby="supplier-receive-title">
    <form method="post" id="supplier-receive-form">@csrf
        <input type="hidden" name="_receive_item_id">
        <h2 id="supplier-receive-title">Registar receção</h2>
        <p class="muted" data-supplier-receive-product></p>
        <label>Quantidade recebida<input type="number" name="quantity" min="1" max="1000000000" required></label>
        <label>Data da receção<input type="date" name="receipt_date" max="{{ today()->toDateString() }}" value="{{ old('receipt_date', '') }}" required></label>
        <label>N.º da guia de entrega do fornecedor<input type="text" name="supplier_guide_reference" maxlength="100" placeholder="Ex.: GD-2026-001" required></label>
        @if($errors->hasAny(['quantity', 'receipt_date', 'supplier_guide_reference']))<p class="stock-dialog-errors" role="alert">{{ $errors->first() }}</p>@endif
        <div class="damage-dialog-actions"><button type="button" class="damage-dialog-dismiss" data-supplier-receive-close>Voltar</button><button type="submit">Confirmar receção</button></div>
    </form>
</dialog>
@endif
@if($canCancel)
<dialog class="damage-dialog supplier-cancel-dialog" id="supplier-cancel-dialog" aria-labelledby="supplier-cancel-title">
    <form method="post" action="{{ route('supplier-orders.cancel', $order) }}">@csrf
        <h2 id="supplier-cancel-title">Cancelar encomenda #{{ $order->id }}</h2>
        <p class="muted">As botijas vazias voltarão ao saldo disponível do armazém.</p>
        <label class="allocation-cancel-reason">Motivo do cancelamento<textarea name="cancellation_reason" rows="3" maxlength="500" required>{{ old('cancellation_reason') }}</textarea></label>
        <div class="damage-dialog-actions"><button type="button" class="damage-dialog-dismiss" data-supplier-cancel-close>Voltar</button><button type="submit" class="allocation-confirm-cancel">Confirmar cancelamento</button></div>
    </form>
</dialog>
@endif
@endsection
@push('scripts')
<script>
(() => {
    const dialog = document.getElementById('supplier-receive-dialog');
    if (!dialog) return;
    const form = document.getElementById('supplier-receive-form');
    const open = button => {
        form.action = button.dataset.url;
        form.elements['_receive_item_id'].value = button.dataset.itemId;
        form.elements.quantity.value = button.dataset.max;
        form.elements.quantity.max = button.dataset.max;
        form.elements.receipt_date.value = '';
        form.elements.supplier_guide_reference.value = '';
        dialog.querySelector('[data-supplier-receive-product]').textContent = button.dataset.product;
        dialog.showModal();
        form.elements.supplier_guide_reference.focus();
    };
    document.querySelectorAll('[data-supplier-receive-open]').forEach(button => button.addEventListener('click', () => open(button)));
    dialog.querySelector('[data-supplier-receive-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', event => { if (event.target === dialog) dialog.close(); });
    const previousItem = @json(old('_receive_item_id'));
    if (previousItem) {
        const button = [...document.querySelectorAll('[data-supplier-receive-open]')].find(item => item.dataset.itemId === String(previousItem));
        if (button) {
            open(button);
            form.elements.quantity.value = @json(old('quantity'));
            form.elements.receipt_date.value = @json(old('receipt_date', ''));
            form.elements.supplier_guide_reference.value = @json(old('supplier_guide_reference', ''));
        }
    }
})();
(() => {
    const dialog = document.getElementById('supplier-cancel-dialog');
    if (!dialog) return;
    document.querySelector('[data-supplier-cancel-open]').addEventListener('click', () => {
        dialog.showModal();
        dialog.querySelector('[name="cancellation_reason"]').focus();
    });
    dialog.querySelector('[data-supplier-cancel-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', event => { if (event.target === dialog) dialog.close(); });
    @if($errors->has('cancellation_reason'))
        dialog.showModal();
    @endif
})();
</script>
@endpush
