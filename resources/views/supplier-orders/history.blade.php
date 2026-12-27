@extends('layouts.app')
@section('title', 'Histórico de encomendas')
@section('content')
<div class="operations-heading">
    <div><span class="section-eyebrow">Controle de botijas</span><h2 class="page-title">Histórico de encomendas</h2><p class="page-subtitle">Consulte os pedidos por receber, recebidos e cancelados.</p></div>
    <a class="small-link" href="{{ route('supplier-orders.index') }}">← Voltar às encomendas</a>
</div>

<section class="panel">
    <form method="get" action="{{ route('supplier-orders.history') }}" class="daily-closure-date-form">
        <label>Estado
            <select name="status">
                <option value="">Todos</option>
                @foreach(['draft' => 'Por receber', 'sent' => 'Por receber', 'partial' => 'Receção parcial', 'received' => 'Recebida', 'cancelled' => 'Cancelada'] as $value => $label)
                    <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <button type="submit">Filtrar</button>
    </form>
    <div class="tablewrap"><table>
        <thead><tr><th>N.º</th><th>Data do pedido</th><th>Produtos</th><th class="num">Encomendadas</th><th class="num">Recebidas</th><th>Estado</th><th>Registado por</th><th>Ação</th></tr></thead>
        <tbody>@forelse($orders as $order)
            <tr>
                <td><strong>#{{ $order->id }}</strong></td>
                <td>{{ $order->created_at->format('d/m/Y H:i') }}</td>
                <td>@foreach($order->items as $item)<div>{{ $item->product?->label ?? 'Produto removido' }}</div>@endforeach</td>
                <td class="num">{{ number_format($order->items->sum('quantity'), 0, ',', '.') }}</td>
                <td class="num">{{ number_format($order->items->sum('received_quantity'), 0, ',', '.') }}</td>
                <td><span class="supplier-status supplier-status-{{ $order->status }}">{{ ['draft' => 'Por receber', 'sent' => 'Por receber', 'partial' => 'Receção parcial', 'received' => 'Recebida', 'cancelled' => 'Cancelada'][$order->status] ?? $order->status }}</span></td>
                <td>{{ $order->createdBy?->name ?? 'Utilizador removido' }}</td>
                <td><a class="small-link" href="{{ route('supplier-orders.show', $order) }}">Ver detalhes</a></td>
            </tr>
        @empty<tr><td colspan="8" class="muted">Não há encomendas com este estado.</td></tr>@endforelse</tbody>
    </table></div>
    {{ $orders->links() }}
</section>
@endsection
