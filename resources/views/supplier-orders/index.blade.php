@extends('layouts.app')
@section('title', 'Encomendas ao fornecedor')
@section('content')
<span class="section-eyebrow">Controle de botijas</span>
<h2 class="page-title">Encomendas ao fornecedor</h2>
<p class="page-subtitle">{{ $canRequest ? 'Prepare os pedidos com as botijas vazias disponíveis no armazém.' : 'Confirme a saída das vazias e registe as botijas com gás recebidas.' }} O saldo muda quando o armazém confirma cada movimento.</p>

<div class="supplier-summary">
    <article><span>Vazias disponíveis no armazém</span><strong>{{ number_format($products->sum('available'), 0, ',', '.') }}</strong><small>Podem ser incluídas numa encomenda</small></article>
    <article><span>Vazias no fornecedor</span><strong>{{ number_format($pending, 0, ',', '.') }}</strong><small>Aguardam receção com gás</small></article>
    <article><span>Encomendas em aberto</span><strong>{{ number_format($openCount, 0, ',', '.') }}</strong><small>Rascunhos e encomendas pendentes</small></article>
</div>

@if($canRequest)
<section class="panel">
    <h2>Preparar encomenda</h2>
    <form method="post" action="{{ route('supplier-orders.store') }}">@csrf
        <div class="supplier-product-heading"><h3>Botijas vazias por produto</h3><span class="muted">Indique as quantidades a encomendar</span></div>
        @if($products->isEmpty())
            <p class="muted">Não há botijas vazias disponíveis no armazém central.</p>
        @else
            <div class="supplier-product-grid">
                @foreach($products as $row)
                    <label class="supplier-product-card"><span><strong>{{ $row['product']->label }}</strong><small>{{ number_format($row['available'], 0, ',', '.') }} vazias disponíveis</small></span>
                        <input type="number" name="quantities[{{ $row['product']->id }}]" min="0" max="{{ min(1000000000, $row['available']) }}" value="{{ old('quantities.'.$row['product']->id, '') }}" inputmode="numeric" aria-label="Quantidade de {{ $row['product']->label }}"></label>
                @endforeach
            </div>
            <button type="submit">Criar encomenda</button>
        @endif
    </form>
</section>
@endif

<section class="panel">
    <h2>Histórico de encomendas</h2>
    <div class="tablewrap"><table>
        <thead><tr><th>N.º</th><th>Data</th><th class="num">Encomendadas</th><th class="num">Recebidas</th><th>Estado</th><th>Ação</th></tr></thead>
        <tbody>@forelse($orders as $order)
            @php($ordered = $order->items->sum('quantity'))
            @php($received = $order->items->sum('received_quantity'))
            <tr><td><strong>#{{ $order->id }}</strong></td><td>{{ $order->created_at->format('d/m/Y H:i') }}</td>
                <td class="num">{{ number_format($ordered, 0, ',', '.') }}</td><td class="num">{{ number_format($received, 0, ',', '.') }}</td>
                <td><span class="supplier-status supplier-status-{{ $order->status }}">{{ ['draft' => 'Por enviar', 'sent' => 'No fornecedor', 'partial' => 'Receção parcial', 'received' => 'Recebida', 'cancelled' => 'Cancelada'][$order->status] ?? $order->status }}</span></td>
                <td><a class="small-link" href="{{ route('supplier-orders.show', $order) }}">Abrir</a></td></tr>
        @empty<tr><td colspan="6" class="muted">Ainda não existem encomendas.</td></tr>@endforelse</tbody>
    </table></div>
    {{ $orders->links() }}
</section>
@endsection
