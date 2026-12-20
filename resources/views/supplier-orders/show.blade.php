@extends('layouts.app')
@section('title', 'Encomenda #'.$order->id)
@section('content')
<a class="small-link" href="{{ route('supplier-orders.index') }}">← Encomendas ao fornecedor</a>
<div class="supplier-order-heading"><div><span class="section-eyebrow">Reposição de botijas</span><h2 class="page-title">Encomenda #{{ $order->id }}</h2><p class="page-subtitle">Criada em {{ $order->created_at->format('d/m/Y H:i') }}</p></div>
    <span class="supplier-status supplier-status-{{ $order->status }}">{{ ['draft' => 'Por enviar', 'sent' => 'No fornecedor', 'partial' => 'Receção parcial', 'received' => 'Recebida', 'cancelled' => 'Cancelada'][$order->status] ?? $order->status }}</span></div>
@if($order->status !== 'cancelled')
    <a class="supplier-print-link" href="{{ route('supplier-orders.print', $order) }}" target="_blank" rel="noopener">Imprimir nota de encomenda</a>
@endif

<div class="supplier-summary">
    <article><span>Botijas da encomenda</span><strong>{{ number_format($order->items->sum('quantity'), 0, ',', '.') }}</strong><small>Vazias previstas para envio</small></article>
    <article><span>Recebidas com gás</span><strong>{{ number_format($order->items->sum('received_quantity'), 0, ',', '.') }}</strong><small>Já entraram no armazém</small></article>
    <article><span>Pendentes no fornecedor</span><strong>{{ number_format(in_array($order->status, ['sent', 'partial']) ? $order->items->sum(fn ($item) => $item->quantity - $item->received_quantity) : 0, 0, ',', '.') }}</strong><small>Botijas ainda por receber</small></article>
</div>

<section class="panel">
    <h2>Produtos</h2>
    <div class="tablewrap"><table>
        <thead><tr><th>Produto</th><th class="num">Encomendadas</th><th class="num">Recebidas</th><th class="num">Pendentes</th>@if(in_array($order->status, ['sent', 'partial']) && $canWarehouse)<th>Registar receção</th>@endif</tr></thead>
        <tbody>@foreach($order->items as $item)
            <tr><td><strong>{{ $item->product?->label ?? 'Produto removido' }}</strong></td><td class="num">{{ number_format($item->quantity, 0, ',', '.') }}</td><td class="num">{{ number_format($item->received_quantity, 0, ',', '.') }}</td><td class="num">{{ number_format($item->quantity - $item->received_quantity, 0, ',', '.') }}</td>
                @if(in_array($order->status, ['sent', 'partial']) && $canWarehouse)<td>@if($item->quantity > $item->received_quantity)
                    <form class="supplier-receive-form" method="post" action="{{ route('supplier-orders.receive', [$order, $item]) }}">@csrf
                        <input type="number" name="quantity" min="1" max="{{ $item->quantity - $item->received_quantity }}" value="{{ $item->quantity - $item->received_quantity }}" aria-label="Quantidade recebida de {{ $item->product?->label }}" required>
                        <button type="submit" class="smallbtn">Receber</button>
                    </form>@else<span class="muted">Concluído</span>@endif</td>@endif</tr>
        @endforeach</tbody>
    </table></div>
    @if($order->status === 'draft')
        <p class="muted supplier-action-note">{{ $canWarehouse ? 'Ao confirmar o envio, as vazias deixam o saldo do armazém e passam a constar no fornecedor.' : 'Aguardar a confirmação da saída pelo armazém central.' }}</p>
        <div class="supplier-actions">
            @if($canWarehouse)<form method="post" action="{{ route('supplier-orders.send', $order) }}" onsubmit="return confirm('Confirmar o envio das botijas vazias ao fornecedor?')">@csrf<button type="submit">Confirmar envio</button></form>@endif
            @if($canCancel)<form method="post" action="{{ route('supplier-orders.cancel', $order) }}" onsubmit="return confirm('Cancelar esta encomenda ainda não enviada?')">@csrf<button type="submit" class="secondary">Cancelar encomenda</button></form>@endif
        </div>
    @endif
</section>

<section class="panel supplier-order-meta">
    <h2>Acompanhamento</h2>
    <p><strong>Criada:</strong> {{ $order->created_at->format('d/m/Y H:i') }} por {{ $order->createdBy?->name ?? 'Utilizador removido' }}</p>
    @if($order->supplier_name)<p><strong>Fornecedor:</strong> {{ $order->supplier_name }}</p>@endif
    @if($order->reference)<p><strong>Referência:</strong> {{ $order->reference }}</p>@endif
    @if($order->sent_at)<p><strong>Enviada:</strong> {{ $order->sent_at->format('d/m/Y H:i') }} por {{ $order->sentBy?->name ?? 'Utilizador removido' }}</p>@endif
    @if($order->received_at)<p><strong>Concluída:</strong> {{ $order->received_at->format('d/m/Y H:i') }}</p>@endif
    @if($order->cancelled_at)<p><strong>Cancelada:</strong> {{ $order->cancelled_at->format('d/m/Y H:i') }}</p>@endif
    @if($order->note)<p><strong>Observação:</strong> {{ $order->note }}</p>@endif
    @if($order->items->flatMap->receipts->isNotEmpty())
        <h3>Receções registadas</h3>
        <div class="tablewrap"><table><thead><tr><th>Data</th><th>Produto</th><th class="num">Quantidade</th><th>Utilizador</th></tr></thead><tbody>
            @foreach($order->items->flatMap(fn ($item) => $item->receipts->map(fn ($receipt) => ['item' => $item, 'receipt' => $receipt]))->sortByDesc(fn ($row) => $row['receipt']->received_at) as $row)
                <tr><td>{{ $row['receipt']->received_at->format('d/m/Y H:i') }}</td><td>{{ $row['item']->product?->label ?? 'Produto removido' }}</td><td class="num">{{ number_format($row['receipt']->quantity, 0, ',', '.') }}</td><td>{{ $row['receipt']->createdBy?->name ?? 'Utilizador removido' }}</td></tr>
            @endforeach
        </tbody></table></div>
    @endif
</section>
@endsection
