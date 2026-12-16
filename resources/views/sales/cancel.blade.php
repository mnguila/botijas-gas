@extends('layouts.app')
@section('title', 'Cancelar venda')
@section('content')
<section class="panel" style="max-width: 760px">
    <span class="section-eyebrow">Confirmação</span>
    <h2>Cancelar venda #{{ str_pad((string) $order->items->min('id'), 6, '0', STR_PAD_LEFT) }}</h2>
    <p class="muted">{{ $order->channel === 'wholesale' ? 'Venda a grosso' : 'Venda por unidade' }} · {{ $order->sold_at->format('d/m/Y H:i') }} · {{ $order->customer?->name ?? 'Cliente genérico' }}</p>
    <div class="sale-lines">
        @foreach($order->items as $item)
            <p>{{ $item->product?->label ?? 'Produto removido' }} · {{ number_format($item->quantity, 0, ',', '.') }} botijas · {{ number_format(($item->quantity - $item->refunded_quantity) * $item->unit_price, 2, ',', '.') }} MT</p>
        @endforeach
    </div>

    @if($order->cancelled_at)
        <p>Esta venda já foi cancelada.</p>
    @elseif(! $canCancel)
        <p>Esta venda já tem um fecho confirmado ou uma troca/reembolso. Regularize esses registos antes de cancelar.</p>
        @if($confirmedClosure && auth()->user()->hasPermission('sales.closings.manage'))
            <p><a class="small-link" href="{{ route('daily-closings.index', ['date' => $confirmedClosure->business_date->toDateString(), 'location_id' => $order->location_id]) }}">Abrir fecho diário desta banca</a></p>
        @endif
    @else
        <p>Ao confirmar, as quantidades desta venda voltam ao estoque correspondente.</p>
        <form method="post" action="{{ route('sales.cancel', $sale) }}">
            @csrf
            <label class="cancel-sale-reason">Motivo do cancelamento
                <textarea name="cancellation_reason" rows="4" maxlength="500" required>{{ old('cancellation_reason') }}</textarea>
            </label>
            <div class="sale-confirm-actions">
                <a class="small-link" href="{{ $order->channel === 'wholesale' ? route('sales.wholesale.index') : route('sales.unit.index') }}">Voltar às vendas</a>
                <button type="submit" class="danger">Confirmar cancelamento</button>
            </div>
        </form>
    @endif
    @if(! $canCancel)
        <p><a class="small-link" href="{{ $order->channel === 'wholesale' ? route('sales.wholesale.index') : route('sales.unit.index') }}">Voltar às vendas</a></p>
    @endif
</section>
@endsection
