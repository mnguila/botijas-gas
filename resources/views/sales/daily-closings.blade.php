@extends('layouts.app')
@section('title', 'Fecho diário das bancas')
@section('content')
<div class="operations-heading">
    <div><span class="section-eyebrow">Armazém central</span><h2 class="page-title">Fecho diário das bancas</h2><p class="page-subtitle">Selecione a banca, confira as vendas já lançadas e registe as devoluções e as vendas que chegaram apenas em papel.</p></div>
    @if(auth()->user()->canRegisterSales())<a class="small-link" href="{{ route('sales.index') }}">Ver vendas →</a>@endif
</div>

<section class="panel">
    <h2>Selecionar banca para o fecho</h2>
    <form method="get" action="{{ route('daily-closings.index') }}" class="daily-closure-date-form">
        <label>Dia da operação<input type="date" name="date" max="{{ now()->toDateString() }}" value="{{ $date }}" required></label>
        <label>Local de venda<select name="location_id" required>
            <option value="">Selecione a banca</option>
            @foreach($closingStands as $row)<option value="{{ $row['stand']->id }}" @selected($locationId === $row['stand']->id)>{{ $row['stand']->name }} · {{ $row['existing'] ? 'fecho concluído' : 'por fechar' }}</option>@endforeach
        </select></label>
        <button type="submit" @disabled($closingStands->isEmpty())>Abrir fecho</button>
    </form>
</section>

<div class="daily-closure-summary" aria-label="Resumo das bancas do dia">
    <article><span>Bancas a conferir</span><strong>{{ $closingStands->count() }}</strong><small>{{ \Carbon\Carbon::parse($date)->format('d/m/Y') }}</small></article>
    <article><span>Fechos concluídos</span><strong>{{ $closedCount }}</strong><small>De {{ $closingStands->count() }} bancas</small></article>
    <article><span>Botijas enviadas no dia</span><strong>{{ number_format($sentTotal, 0, ',', '.') }}</strong><small>Somando todas as bancas</small></article>
</div>

<div class="daily-closure-list">
    @forelse($selectedClosingStand ? [$selectedClosingStand] : [] as $row)
        @php($stand = $row['stand'])
        @php($sent = $row['sent'])
        @php($standBalances = $row['standBalances'])
        @php($emptyBalances = $row['emptyBalances'])
        @php($digitalSales = $row['digitalSales'])
        @php($productIds = $row['productIds'])
        @php($existing = $row['existing'])
        @php($isOldForm = old('location_id') == $stand->id && old('business_date') === $date)
        <section class="panel daily-closure-stand @if($locationId === $stand->id) daily-closure-stand-selected @endif" id="banca-{{ $stand->id }}">
            <div class="daily-closure-stand-heading">
                <div>
                    <span class="section-eyebrow">Banca · {{ \Carbon\Carbon::parse($date)->format('d/m/Y') }}</span>
                    <h2>{{ $stand->name }}@unless($stand->is_active) <small>(inativa)</small>@endunless</h2>
                </div>
                <span class="daily-closure-status {{ $existing ? 'is-closed' : 'is-open' }}">{{ $existing ? 'Fecho concluído' : 'Por fechar' }}</span>
            </div>
            <div class="daily-closure-stand-metrics">
                <span><strong>{{ number_format($sent->sum(), 0, ',', '.') }}</strong> enviadas hoje</span>
                <span><strong>{{ number_format($standBalances->sum(), 0, ',', '.') }}</strong> no saldo da banca</span>
                @if($digitalSales->sum('quantity') > 0)<span><strong>{{ number_format($digitalSales->sum('quantity'), 0, ',', '.') }}</strong> já vendidas no sistema</span>@endif
                @if($sent->isEmpty())<span class="daily-closure-pending">Só saldo pendente de dias anteriores</span>@endif
            </div>
            @if($existing)
                <p class="muted">O fecho desta banca já foi registado. Consulte os valores no histórico abaixo.</p>
            @else
                <p class="muted">As vendas já lançadas na banca foram descontadas do saldo. Introduza as cheias devolvidas e apenas as vendas ainda anotadas em papel. Cada vazia recebida em papel corresponde a uma venda de gás; a venda de botija com gás é indicada separadamente.</p>
                <form method="post" action="{{ route('daily-closings.store') }}" data-daily-closure-form data-digital-total-cents="{{ $digitalSales->sum('total_cents') }}">@csrf
                    <input type="hidden" name="business_date" value="{{ $date }}">
                    <input type="hidden" name="location_id" value="{{ $stand->id }}">
                    <div class="tablewrap"><table>
                        <thead><tr><th>Produto</th><th class="num">Cheias devolvidas</th><th class="num">Vazias recebidas</th><th class="num">Venda de botija + gás</th><th class="num">Vazias existentes na banca a devolver</th><th>Preços por unidade</th></tr></thead>
                        <tbody>@foreach($productIds as $productId)@php($product = $products[$productId] ?? null)@php($quantity = (int) ($sent[$productId] ?? 0))@php($balance = (int) ($standBalances[$productId] ?? 0))@php($digital = $digitalSales->get($productId, ['quantity' => 0, 'no_exchange_quantity' => 0, 'total_cents' => 0]))<tr data-closure-line data-balance="{{ $balance }}" data-empty-balance="{{ (int) ($emptyBalances[$productId] ?? 0) }}" data-exchange-price="{{ $product?->unit_price ?? 0 }}" data-noexchange-price="{{ $product?->unit_no_exchange_price ?? 0 }}">
                            <td><strong>{{ $product?->label ?? 'Produto #'.$productId }}</strong></td>
                            <td><input aria-label="Cheias devolvidas de {{ $product?->label }} para {{ $stand->name }}" type="number" name="lines[{{ $productId }}][full_return]" data-closure-full min="0" max="{{ $balance }}" value="{{ $isOldForm ? old("lines.{$productId}.full_return", min($balance, max(0, $quantity - $digital['quantity']))) : min($balance, max(0, $quantity - $digital['quantity'])) }}" required></td>
                            <td><input aria-label="Vazias devolvidas de {{ $product?->label }} para {{ $stand->name }}" type="number" name="lines[{{ $productId }}][empty_return]" data-closure-empty min="0" max="{{ $balance }}" value="{{ $isOldForm ? old("lines.{$productId}.empty_return", 0) : 0 }}" required></td>
                            <td><input aria-label="Vendas sem troca de {{ $product?->label }} para {{ $stand->name }}" type="number" name="lines[{{ $productId }}][no_exchange_quantity]" data-closure-noexchange min="0" max="{{ $balance }}" value="{{ $isOldForm ? old("lines.{$productId}.no_exchange_quantity", 0) : 0 }}" required></td>
                            <td><input aria-label="Vazias já na banca a devolver de {{ $product?->label }} para {{ $stand->name }}" type="number" name="lines[{{ $productId }}][empty_stock_return]" data-closure-empty-stock-return min="0" max="{{ $emptyBalances[$productId] ?? 0 }}" value="{{ $isOldForm ? old("lines.{$productId}.empty_stock_return", $emptyBalances[$productId] ?? 0) : ($emptyBalances[$productId] ?? 0) }}" required></td>
                            <td class="daily-closure-prices"><span>Venda de gás: {{ number_format($product?->unit_price ?? 0, 2, ',', '.') }} MT</span><span>Venda de botija com gás: {{ (float) ($product?->unit_no_exchange_price ?? 0) > 0 ? number_format($product->unit_no_exchange_price, 2, ',', '.').' MT' : 'Por definir' }}</span></td>
                        </tr>@endforeach</tbody>
                    </table></div>
                    <div class="daily-closure-sale-values" aria-label="Valores das vendas neste fecho">
                        <article><span>Já registado na banca</span><strong>{{ number_format($digitalSales->sum('total_cents') / 100, 2, ',', '.') }} MT</strong><small>Vendas confirmadas neste fecho</small></article>
                        <article><span>Venda de gás · papel</span><strong data-closure-exchange-value>0,00 MT</strong><small>Botijas vazias recebidas</small></article>
                        <article><span>Venda de botija com gás · papel</span><strong data-closure-noexchange-value>0,00 MT</strong><small>Sem entrega de botija vazia</small></article>
                        <article><span>Total vendido</span><strong data-closure-total-value>0,00 MT</strong><small>Digital e papel, sem duplicar</small></article>
                    </div>
                    <p class="daily-closure-balance-message" data-closure-balance-message role="status"></p>
                    <div class="fields daily-closure-notes">
                        <label data-closure-difference>Motivo das botijas por devolver <span class="muted">(obrigatório se ficarem cheias ou vazias na banca)</span><input name="difference_reason" maxlength="1000" value="{{ $isOldForm ? old('difference_reason') : '' }}" placeholder="Ex.: 2 botijas ainda não chegaram ao armazém"></label>
                        <label>Observação <span class="muted">(opcional)</span><input name="note" maxlength="1000" value="{{ $isOldForm ? old('note') : '' }}"></label>
                    </div>
                    <button type="submit">Registar fecho de {{ $stand->name }}</button>
                </form>
            @endif
        </section>
    @empty
        <section class="panel daily-closure-empty">
            <h2>{{ $closingStands->isEmpty() ? 'Sem bancas para conferir' : 'Selecione uma banca' }}</h2>
            <p class="muted">{{ $closingStands->isEmpty() ? 'Não há envios nem botijas pendentes nas bancas para esta data.' : 'Escolha o local de venda acima para introduzir as quantidades do fecho.' }}</p>
        </section>
    @endforelse
</div>

<section class="panel">
    <h2>Histórico de fechos</h2>
    <div class="tablewrap"><table>
        <thead><tr><th>Dia</th><th>Posto de Venda</th><th>Produtos</th><th class="num">Enviadas</th><th class="num">Botijas Cheias</th><th class="num">Vazias da banca devolvidas</th><th class="num">Já vendidas na banca</th><th class="num">Vendidas no fecho</th><th class="num">Venda de botija com gás</th><th class="num">Em dívida</th><th class="num">Valor total</th><th>Registado por</th><th>Ações</th></tr></thead>
        <tbody>@forelse($history as $closure)<tr>
            <td>{{ $closure->business_date->format('d/m/Y') }}@if($closure->cancelled_at)<small class="sale-date">Cancelado</small>@endif</td>
            <td>{{ $closure->location?->name ?? '—' }}</td>
            <td><div class="sale-lines">@foreach($closure->items as $item)<div>{{ $item->product?->label ?? 'Produto removido' }}</div>@endforeach</div></td>
            <td class="num">{{ number_format($closure->items->sum('sent_quantity'), 0, ',', '.') }}</td>
            <td class="num">{{ number_format($closure->items->sum('full_return_quantity'), 0, ',', '.') }}</td>
            <td class="num">{{ number_format($closure->items->sum('empty_stock_return_quantity'), 0, ',', '.') }}</td>
            <td class="num">{{ number_format($closure->items->sum('digital_sold_quantity'), 0, ',', '.') }}</td>
            <td class="num">{{ number_format($closure->items->sum('sold_quantity'), 0, ',', '.') }}</td>
            <td class="num">{{ number_format($closure->items->sum('no_exchange_quantity') + $closure->items->sum('digital_no_exchange_quantity'), 0, ',', '.') }}</td>
            <td class="num">@foreach($closure->items as $item)@php($debt = $item->debt_after_quantity ?? max(0, $item->sent_quantity - $item->full_return_quantity - $item->sold_quantity))@if($debt > 0)<div>{{ $item->product?->label ?? 'Produto #'.$item->product_id }}: {{ $debt }}</div>@endif @endforeach @if($closure->difference_reason)<details><summary>Motivo</summary><p>{{ $closure->difference_reason }}</p></details>@endif</td>
            <td class="num">{{ number_format($closure->items->sum(fn ($item) => (float) $item->digital_sales_total + $item->empty_return_quantity * (float) $item->unit_price + $item->no_exchange_quantity * (float) $item->no_exchange_unit_price), 2, ',', '.') }} MT</td>
            <td>{{ $closure->createdBy?->name ?? '—' }}</td>
            <td>
                @if(!$closure->cancelled_at)<form method="post" action="{{ route('daily-closings.cancel', $closure) }}">@csrf
                    <input name="cancellation_reason" maxlength="500" placeholder="Motivo obrigatório" aria-label="Motivo do cancelamento do fecho" required>
                    <button class="smallbtn danger" type="submit">Cancelar fecho</button>
                </form>@elseif($closure->cancellation_reason)<details><summary>Motivo</summary><p>{{ $closure->cancellation_reason }}</p></details>@endif
            </td>
        </tr>@empty<tr><td colspan="13" class="muted">Ainda não há fechos registados.</td></tr>@endforelse</tbody>
    </table></div>
    @if($history->hasPages())<nav class="history-pages" aria-label="Páginas dos fechos">@if($history->previousPageUrl())<a href="{{ $history->previousPageUrl() }}">← Anterior</a>@endif<span>Página {{ $history->currentPage() }} de {{ $history->lastPage() }}</span>@if($history->nextPageUrl())<a href="{{ $history->nextPageUrl() }}">Próxima →</a>@endif</nav>@endif
</section>
@endsection
@push('scripts')
<script>
document.querySelectorAll('[data-daily-closure-form]').forEach(form => {
    const rows = [...form.querySelectorAll('[data-closure-line]')];
    const reason = form.querySelector('[data-closure-difference]');
    const reasonInput = reason.querySelector('input');
    const message = form.querySelector('[data-closure-balance-message]');
    const submit = form.querySelector('button[type="submit"]');
    const money = cents => `${new Intl.NumberFormat('pt-MZ', {minimumFractionDigits: 2, maximumFractionDigits: 2}).format(cents / 100)} MT`;
    const update = () => {
        let withExchange = 0;
        let withoutExchange = 0;
        let missing = 0;
        let excess = 0;
        let emptyMissing = 0;
        let emptyExcess = 0;
        rows.forEach(row => {
            const full = Math.max(0, Number(row.querySelector('[data-closure-full]').value) || 0);
            const empty = Math.max(0, Number(row.querySelector('[data-closure-empty]').value) || 0);
            const noExchange = Math.max(0, Number(row.querySelector('[data-closure-noexchange]').value) || 0);
            const emptyStockReturn = Math.max(0, Number(row.querySelector('[data-closure-empty-stock-return]').value) || 0);
            const difference = Number(row.dataset.balance) - full - empty - noExchange;
            missing += Math.max(0, difference);
            excess += Math.max(0, -difference);
            emptyMissing += Math.max(0, Number(row.dataset.emptyBalance) - emptyStockReturn);
            emptyExcess += Math.max(0, emptyStockReturn - Number(row.dataset.emptyBalance));
            withExchange += empty * Math.round(Number(row.dataset.exchangePrice) * 100);
            withoutExchange += noExchange * Math.round(Number(row.dataset.noexchangePrice) * 100);
        });
        form.querySelector('[data-closure-exchange-value]').textContent = money(withExchange);
        form.querySelector('[data-closure-noexchange-value]').textContent = money(withoutExchange);
        form.querySelector('[data-closure-total-value]').textContent = money(withExchange + withoutExchange + Number(form.dataset.digitalTotalCents || 0));
        reason.hidden = missing === 0 && emptyMissing === 0;
        reasonInput.required = missing > 0 || emptyMissing > 0;
        submit.disabled = excess > 0 || emptyExcess > 0;
        message.className = `daily-closure-balance-message ${excess || emptyExcess ? 'is-error' : missing || emptyMissing ? 'is-debt' : 'is-clear'}`;
        message.textContent = excess || emptyExcess
            ? 'As quantidades excedem o saldo da banca. Corrija antes de registar o fecho.'
            : missing || emptyMissing
                ? `${missing} cheia(s) e ${emptyMissing} vazia(s) por devolver. Indique o motivo da diferença.`
                : 'Conferência completa: as vendas e as botijas devolvidas correspondem ao saldo da banca.';
    };
    form.addEventListener('input', update);
    update();
});
</script>
@endpush
