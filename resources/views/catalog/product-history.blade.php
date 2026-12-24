@extends('layouts.app')
@section('title', 'Histórico do produto')
@section('content')
<div class="product-history-heading">
    <div><span class="section-eyebrow">Rastreio do estoque</span><h2 class="page-title">{{ $product->label }}</h2><p class="page-subtitle">Movimentos registados para este tipo de botija, do mais recente ao mais antigo.</p></div>
    <div class="product-history-heading-actions"><a class="small-link" href="{{ route('products.index') }}">← Voltar aos produtos</a>@if(auth()->user()->hasPermission('documents.print'))<a class="small-link" href="{{ route('products.history.print', ['product' => $product, ...$filters]) }}" target="_blank" rel="noopener">Imprimir histórico</a>@endif</div>
</div>

<section class="panel product-history-panel">
    <form class="product-history-filters" method="get" action="{{ route('products.history', $product) }}">
        <label>De<input type="date" name="from" value="{{ $filters['from'] ?? '' }}"></label>
        <label>Até<input type="date" name="to" value="{{ $filters['to'] ?? '' }}"></label>
        <button type="submit">Filtrar</button>
        @if($filters)<a class="small-link" href="{{ route('products.history', $product) }}">Limpar filtro</a>@endif
    </form>
    <div class="product-history-panel-heading"><div><span class="section-eyebrow">Histórico</span><h2>Movimentos do produto</h2></div><span class="product-history-count">{{ number_format($history->total(), 0, ',', '.') }} movimentos</span></div>
    <p class="product-history-help">Nas vendas e trocas, os saldos de cheias e vazias representam o total da empresa para este produto. As alocações e devoluções entre banca e armazém mudam o local das botijas, sem alterar esse total. “—” indica que o saldo anterior ou posterior não pode ser confirmado nos registos antigos.</p>
    <div class="tablewrap product-history-tablewrap"><table class="product-history-table">
        <thead><tr><th>Data</th><th>Movimento</th><th class="num">Botijas</th><th class="num">Saldo anterior</th><th class="num">Saldo depois</th><th>Local</th><th>Registado por</th><th>Estado</th></tr></thead>
        <tbody>@forelse($history as $event)
            <tr class="{{ $event['status'] === 'Cancelada' || $event['status'] === 'Cancelado' ? 'is-cancelled' : '' }}">
                <td><time datetime="{{ $event['date']->toIso8601String() }}">{{ $event['date']->format('d/m/Y H:i') }}</time></td>
                <td class="product-history-operation"><strong>{{ $event['type'] }}</strong><small>{{ $event['description'] }}</small></td>
                <td class="num product-history-quantity">{{ $event['quantity'] < 0 ? '−' : '' }}{{ number_format(abs($event['quantity']), 0, ',', '.') }}</td>
                <td class="num">@if($event['balanceBefore'] !== null || $event['emptyBefore'] !== null)@if($event['balanceBefore'] !== null)<span class="product-history-balance-line">Cheias: {{ number_format($event['balanceBefore'], 0, ',', '.') }}</span>@endif @if($event['emptyBefore'] !== null)<span class="product-history-balance-line">Vazias: {{ number_format($event['emptyBefore'], 0, ',', '.') }}</span>@endif @else—@endif</td>
                <td class="num">@if($event['balanceAfter'] !== null || $event['emptyAfter'] !== null)@if($event['balanceAfter'] !== null)<span class="product-history-balance-line">Cheias: {{ number_format($event['balanceAfter'], 0, ',', '.') }}</span>@endif @if($event['emptyAfter'] !== null)<span class="product-history-balance-line">Vazias: {{ number_format($event['emptyAfter'], 0, ',', '.') }}</span>@endif @else—@endif</td>
                <td>{{ $event['place'] }}</td><td>{{ $event['user'] }}</td><td><span class="product-history-status">{{ $event['status'] }}</span></td>
            </tr>
        @empty<tr><td colspan="8" class="product-history-empty">Ainda não há movimentos registados para este produto.</td></tr>@endforelse</tbody>
    </table></div>
    @if($history->hasPages())
        <nav class="history-pages" aria-label="Páginas do histórico">
            @if($history->previousPageUrl())<a href="{{ $history->previousPageUrl() }}">← Anterior</a>@endif
            <span>Página {{ $history->currentPage() }} de {{ $history->lastPage() }}</span>
            @if($history->nextPageUrl())<a href="{{ $history->nextPageUrl() }}">Próxima →</a>@endif
        </nav>
    @endif
</section>
@endsection
