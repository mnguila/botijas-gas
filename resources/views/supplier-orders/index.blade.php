@extends('layouts.app')
@section('title', 'Encomendas ao fornecedor')
@section('content')
<div class="operations-heading">
    <div><span class="section-eyebrow">Controle de botijas</span><h2 class="page-title">Encomendas ao fornecedor</h2></div>
    <a class="small-link" href="{{ route('supplier-orders.history') }}">Ver histórico de encomendas →</a>
</div>
<p class="page-subtitle">{{ $canRequest ? 'Prepare os pedidos com as botijas vazias disponíveis no armazém.' : 'Registe as botijas com gás recebidas.' }} As vazias são reservadas ao criar a encomenda e as cheias entram no estoque quando a receção é registada.</p>

<div class="supplier-summary">
    <article><span>Vazias disponíveis no armazém</span><strong>{{ number_format($products->sum('available'), 0, ',', '.') }}</strong><small>Podem ser incluídas numa encomenda</small></article>
    <article><span>Vazias no fornecedor</span><strong>{{ number_format($pending, 0, ',', '.') }}</strong><small>Aguardam receção com gás</small></article>
    <article><span>Encomendas em aberto</span><strong>{{ number_format($openCount, 0, ',', '.') }}</strong><small>Aguardam receção</small></article>
</div>

@if($canRequest)
<section class="panel">
    <h2>Preparar encomenda</h2>
    <form method="post" action="{{ route('supplier-orders.store') }}">@csrf
        <div class="supplier-product-heading"><h3>Botijas vazias por produto</h3><span class="muted">Indique as quantidades a encomendar</span></div>
        @if($products->isEmpty())
            <p class="muted">Não há botijas vazias disponíveis no armazém central.</p>
        @else
            <label class="supplier-product-search" for="supplier-product-search">Procurar produto
                <input id="supplier-product-search" type="search" placeholder="Escreva a marca ou o peso da botija" autocomplete="off" aria-controls="supplier-product-grid">
            </label>
            <div class="supplier-product-grid" id="supplier-product-grid">
                @foreach($products as $row)
                    <label class="supplier-product-card" data-supplier-product="{{ $row['product']->label }}"><span><strong>{{ $row['product']->label }}</strong><small>{{ number_format($row['available'], 0, ',', '.') }} vazias disponíveis</small></span>
                        <input type="number" name="quantities[{{ $row['product']->id }}]" min="0" max="{{ min(1000000000, $row['available']) }}" value="{{ old('quantities.'.$row['product']->id, '') }}" inputmode="numeric" aria-label="Quantidade de {{ $row['product']->label }}"></label>
                @endforeach
            </div>
            <p class="muted" id="supplier-product-search-empty" hidden>Nenhum produto corresponde à pesquisa.</p>
            <button type="submit">Criar encomenda</button>
        @endif
    </form>
</section>
@endif

<section class="panel">
    <h2>Encomendas por receber</h2>
    <div class="tablewrap"><table>
        <thead><tr><th>N.º</th><th>Data</th><th class="num">Encomendadas</th><th class="num">Recebidas</th><th>Estado</th><th>Ação</th></tr></thead>
        <tbody>@forelse($orders as $order)
            @php($ordered = $order->items->sum('quantity'))
            @php($received = $order->items->sum('received_quantity'))
            <tr><td><strong>#{{ $order->id }}</strong></td><td>{{ $order->created_at->format('d/m/Y H:i') }}</td>
                <td class="num">{{ number_format($ordered, 0, ',', '.') }}</td><td class="num">{{ number_format($received, 0, ',', '.') }}</td>
                <td><span class="supplier-status supplier-status-{{ $order->status }}">{{ ['draft' => 'Por receber', 'sent' => 'Por receber', 'partial' => 'Receção parcial', 'received' => 'Recebida', 'cancelled' => 'Cancelada'][$order->status] ?? $order->status }}</span></td>
                <td><div class="supplier-order-list-actions"><a class="small-link" href="{{ route('supplier-orders.show', $order) }}">Abrir</a>
                    @if($canRequest && (auth()->user()->is_super_admin || $order->created_by_user_id === auth()->id()) && in_array($order->status, ['draft', 'sent'], true) && $order->items->every(fn ($item) => (int) $item->received_quantity === 0))
                        <button type="button" class="smallbtn danger" data-supplier-cancel-open data-order-id="{{ $order->id }}" data-url="{{ route('supplier-orders.cancel', $order) }}">Cancelar</button>
                    @endif
                </div></td></tr>
        @empty<tr><td colspan="6" class="muted">Não há encomendas por receber. Consulte o histórico para ver as encomendas concluídas ou canceladas.</td></tr>@endforelse</tbody>
    </table></div>
    {{ $orders->links() }}
</section>
@if($canRequest)
<dialog class="damage-dialog supplier-cancel-dialog" id="supplier-cancel-dialog" aria-labelledby="supplier-cancel-title">
    <form method="post" id="supplier-cancel-form">@csrf
        <input type="hidden" name="_cancel_order_id">
        <h2 id="supplier-cancel-title">Cancelar encomenda <span data-supplier-cancel-number></span></h2>
        <p class="muted">As botijas vazias voltarão ao saldo disponível do armazém.</p>
        <label class="allocation-cancel-reason">Motivo do cancelamento<textarea name="cancellation_reason" rows="3" maxlength="500" required></textarea></label>
        <div class="damage-dialog-actions"><button type="button" class="damage-dialog-dismiss" data-supplier-cancel-close>Voltar</button><button type="submit" class="allocation-confirm-cancel">Confirmar cancelamento</button></div>
    </form>
</dialog>
@endif
@endsection
@push('scripts')
<script>
(() => {
    const search = document.getElementById('supplier-product-search');
    if (!search) return;
    const cards = [...document.querySelectorAll('[data-supplier-product]')];
    const empty = document.getElementById('supplier-product-search-empty');
    const normalize = value => value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase('pt-MZ').trim();
    const filter = () => {
        const terms = normalize(search.value).split(/\s+/).filter(Boolean);
        let matches = 0;
        cards.forEach(card => {
            const found = terms.every(term => normalize(card.dataset.supplierProduct).includes(term));
            if (found) matches++;
            card.hidden = !found && !(Number(card.querySelector('input[type="number"]').value) > 0);
        });
        empty.hidden = matches > 0 || terms.length === 0;
    };
    search.addEventListener('input', filter);
    filter();
})();
(() => {
    const dialog = document.getElementById('supplier-cancel-dialog');
    if (!dialog) return;
    const form = document.getElementById('supplier-cancel-form');
    const open = button => {
        form.action = button.dataset.url;
        form.elements['_cancel_order_id'].value = button.dataset.orderId;
        dialog.querySelector('[data-supplier-cancel-number]').textContent = '#' + button.dataset.orderId;
        form.elements['cancellation_reason'].value = '';
        dialog.showModal();
        form.elements['cancellation_reason'].focus();
    };
    document.querySelectorAll('[data-supplier-cancel-open]').forEach(button => button.addEventListener('click', () => open(button)));
    dialog.querySelector('[data-supplier-cancel-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', event => { if (event.target === dialog) dialog.close(); });
    const previousId = @json(old('_cancel_order_id'));
    if (previousId) {
        const button = [...document.querySelectorAll('[data-supplier-cancel-open]')].find(item => item.dataset.orderId === String(previousId));
        if (button) {
            open(button);
            form.elements['cancellation_reason'].value = @json(old('cancellation_reason', ''));
        }
    }
})();
</script>
@endpush
