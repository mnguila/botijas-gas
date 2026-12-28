@extends('layouts.app')
@section('title', 'Fecho diário das bancas')
@section('content')
<div class="operations-heading">
    <div><span class="section-eyebrow">Armazém central</span><h2 class="page-title">Fecho diário das bancas</h2><p class="page-subtitle">Selecione a banca, confira as vendas já lançadas e registe as devoluções e as vendas que chegaram apenas em papel.</p></div>
    <div class="product-page-actions">@if(auth()->user()->hasPermission('documents.print'))<a class="small-link" href="{{ route('daily-closings.print', ['date' => $date]) }}" target="_blank" rel="noopener">Imprimir resumo do dia</a>@endif @if(auth()->user()->canRegisterSales())<a class="small-link" href="{{ route('sales.index') }}">Ver vendas →</a>@endif</div>
</div>

<section class="panel">
    <h2>Bancas para o fecho</h2>
    <form method="get" action="{{ route('daily-closings.index') }}" class="daily-closure-date-form">
        @if($historyDate !== now()->toDateString())<input type="hidden" name="history_date" value="{{ $historyDate }}">@endif
        <label>Dia da operação<input type="date" name="date" max="{{ now()->toDateString() }}" value="{{ $date }}" required></label>
        <button type="submit">Ver bancas</button>
    </form>
    @if($closingStands->isNotEmpty())
        <div class="daily-closure-cards" aria-label="Bancas com botijas para conferir">
            @foreach($closingStands as $row)
                @php($stand = $row['stand'])
                @php($sentQuantity = $row['sent']->sum())
                @php($stillAtStand = $row['standBalances']->sum() + $row['emptyBalances']->sum())
                <a class="daily-closure-card {{ $locationId === $stand->id ? 'is-selected' : '' }}" data-closure-card="{{ $stand->id }}" href="{{ route('daily-closings.index', ['date' => $date, 'location_id' => $stand->id, 'history_date' => $historyDate]).'#banca-'.$stand->id }}" @if($locationId === $stand->id) aria-current="true" @endif>
                    <span class="daily-closure-card-heading"><strong>{{ $stand->name }}</strong><span class="daily-closure-status {{ $row['existing'] ? 'is-closed' : 'is-open' }}">{{ $row['existing'] ? 'Fecho concluído' : 'Por fechar' }}</span></span>
                    <span class="daily-closure-card-count">{{ number_format($sentQuantity, 0, ',', '.') }} <small>botijas enviadas no dia</small></span>
                    @if($row['existing'] && $stillAtStand > 0)<span class="daily-closure-card-note">{{ number_format($stillAtStand, 0, ',', '.') }} {{ $stillAtStand === 1 ? 'botija continua alocada' : 'botijas continuam alocadas' }} à banca</span>
                    @elseif($sentQuantity === 0)<span class="daily-closure-card-note">Saldo ou vendas pendentes de conferência</span>@endif
                    <span class="daily-closure-card-action">{{ $row['existing'] ? 'Ver fecho' : 'Abrir fecho' }} →</span>
                </a>
            @endforeach
        </div>
    @else
        <p class="muted daily-closure-no-cards">Não há bancas com envios, vendas ou saldo pendente para este dia.</p>
    @endif
</section>

<div class="daily-closure-summary" aria-label="Resumo das bancas do dia">
    <article><span>Bancas a conferir</span><strong>{{ $closingStands->count() }}</strong><small>{{ \Carbon\Carbon::parse($date)->format('d/m/Y') }}</small></article>
    <article><span>Fechos concluídos</span><strong>{{ $closedCount }}</strong><small>De {{ $closingStands->count() }} bancas</small></article>
    <article><span>Botijas enviadas no dia</span><strong>{{ number_format($sentTotal, 0, ',', '.') }}</strong><small>Somando todas as bancas</small></article>
</div>

<div class="daily-closure-list">
    @foreach($selectedClosingStand ? [$selectedClosingStand] : [] as $row)
        @php($stand = $row['stand'])
        @php($sent = $row['sent'])
        @php($standBalances = $row['standBalances'])
        @php($emptyBalances = $row['emptyBalances'])
        @php($digitalSales = $row['digitalSales'])
        @php($productIds = $row['productIds'])
        @php($existing = $row['existing'])
        @php($isOldForm = old('location_id') == $stand->id && old('business_date') === $date)
        <dialog class="daily-closure-dialog" id="banca-{{ $stand->id }}" data-daily-closure-dialog aria-labelledby="daily-closure-title-{{ $stand->id }}">
        <section class="panel daily-closure-stand daily-closure-stand-selected">
            <button type="button" class="daily-closure-dialog-close" data-daily-closure-close aria-label="Fechar fecho de {{ $stand->name }}">×</button>
            <div class="daily-closure-stand-heading">
                <div>
                    <span class="section-eyebrow">Banca · {{ \Carbon\Carbon::parse($date)->format('d/m/Y') }}</span>
                    <h2 id="daily-closure-title-{{ $stand->id }}">{{ $stand->name }}@unless($stand->is_active) <small>(inativa)</small>@endunless</h2>
                </div>
                <span class="daily-closure-status {{ $existing ? 'is-closed' : 'is-open' }}">{{ $existing ? 'Fecho concluído' : 'Por fechar' }}</span>
            </div>
            @if(session('success'))<div class="alert" role="status">{{ session('success') }}</div>@endif
            @if($errors->any() && old('location_id') == $stand->id)
                <div class="stock-dialog-errors" role="alert"><strong>Verifique os dados do fecho:</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
            @endif
            <div class="daily-closure-stand-metrics">
                <span><strong>{{ number_format($sent->sum(), 0, ',', '.') }}</strong> enviadas hoje</span>
                <span><strong>{{ number_format($standBalances->sum(), 0, ',', '.') }}</strong> no saldo da banca</span>
                @if($digitalSales->sum('quantity') > 0)<span><strong>{{ number_format($digitalSales->sum('quantity'), 0, ',', '.') }}</strong> já vendidas no sistema</span>@endif
                @if($sent->isEmpty())<span class="daily-closure-pending">Só saldo pendente de dias anteriores</span>@endif
            </div>
            @if($existing)
                <p class="muted">O fecho desta banca já foi registado. Consulte os valores no histórico abaixo.</p>
            @elseif($pendingEarlierClosure)
                <div class="stock-dialog-errors" role="alert">
                    <strong>Existe um fecho anterior por concluir.</strong>
                    <p>Feche primeiro {{ $stand->name }} no dia {{ \Carbon\Carbon::parse($pendingEarlierClosure->business_date)->format('d/m/Y') }} para depois registar o fecho deste dia.</p>
                    <a class="small-link" href="{{ route('daily-closings.index', ['date' => $pendingEarlierClosure->business_date, 'location_id' => $stand->id]) }}">Abrir o fecho pendente →</a>
                </div>
            @else
                <form method="post" action="{{ route('daily-closings.store') }}" data-daily-closure-form data-stand-name="{{ $stand->name }}" data-business-date="{{ \Carbon\Carbon::parse($date)->format('d/m/Y') }}" data-digital-total-cents="{{ $digitalSales->sum('total_cents') }}">@csrf
                    <input type="hidden" name="business_date" value="{{ $date }}">
                    <input type="hidden" name="location_id" value="{{ $stand->id }}">
                    <div class="daily-closure-form-heading"><span class="section-eyebrow">Conferência</span><h3>Quantidades por produto</h3></div>
                    <div class="daily-closure-product-list">
                        @foreach($productIds as $productId)
                            @php($product = $products[$productId] ?? null)
                            @php($quantity = (int) ($sent[$productId] ?? 0))
                            @php($balance = (int) ($standBalances[$productId] ?? 0))
                            @php($emptyBalance = (int) ($emptyBalances[$productId] ?? 0))
                            @php($digital = $digitalSales->get($productId, ['quantity' => 0, 'no_exchange_quantity' => 0, 'total_cents' => 0]))
                            <fieldset class="daily-closure-product-card" data-closure-line data-balance="{{ $balance }}" data-empty-balance="{{ $emptyBalance }}" data-exchange-price="{{ $product?->unit_price ?? 0 }}" data-noexchange-price="{{ $product?->unit_no_exchange_price ?? 0 }}">
                                <legend>{{ $product?->label ?? 'Produto #'.$productId }}</legend>
                                <div class="daily-closure-product-context"><span>{{ number_format($balance, 0, ',', '.') }} com gás no saldo da banca</span>@if($digital['quantity'] > 0)<span>{{ number_format($digital['quantity'], 0, ',', '.') }} já vendidas no sistema</span>@endif</div>
                                <div class="daily-closure-product-fields">
                                    <label>Cheias devolvidas<input aria-label="Cheias devolvidas de {{ $product?->label }} para {{ $stand->name }}" type="number" name="lines[{{ $productId }}][full_return]" data-closure-full min="0" max="{{ $balance }}" inputmode="numeric" value="{{ $isOldForm ? old("lines.{$productId}.full_return", $balance) : $balance }}" required></label>
                                    <label>Vazias recebidas<input aria-label="Vazias devolvidas de {{ $product?->label }} para {{ $stand->name }}" type="number" name="lines[{{ $productId }}][empty_return]" data-closure-empty min="0" max="{{ $balance }}" inputmode="numeric" value="{{ $isOldForm ? old("lines.{$productId}.empty_return", 0) : 0 }}" required></label>
                                    @if((float) ($product?->unit_no_exchange_price ?? 0) > 0)
                                        <label>Vendidas sem troca<input aria-label="Vendas sem troca de {{ $product?->label }} para {{ $stand->name }}" type="number" name="lines[{{ $productId }}][no_exchange_quantity]" data-closure-noexchange min="0" max="{{ $balance }}" inputmode="numeric" value="{{ $isOldForm ? old("lines.{$productId}.no_exchange_quantity", 0) : 0 }}" required></label>
                                    @endif
                                </div>
                                @if($product?->allow_model_exchange && $exchangeProducts->contains(fn ($candidate) => $candidate->id !== $productId && (float) $candidate->weight_kg === (float) $product->weight_kg))
                                    <div class="daily-closure-cross">
                                        <strong>Troca por outro modelo</strong>
                                        <p class="muted">O cliente levou {{ $product->label }} e entregou uma vazia de outro modelo com {{ $product->weight_kg }} kg.</p>
                                        <div data-closure-cross-list>
                                            @if($isOldForm)
                                                @foreach(old('exchanges', []) as $exchangeIndex => $exchange)
                                                    @if((int) ($exchange['sold_product_id'] ?? 0) === $productId)
                                                        <div class="daily-closure-cross-row" data-closure-cross-row>
                                                            <input type="hidden" name="exchanges[{{ $exchangeIndex }}][sold_product_id]" value="{{ $productId }}">
                                                            <label>Vazia recebida<select name="exchanges[{{ $exchangeIndex }}][returned_product_id]" required><option value="">Selecione o modelo</option>@foreach($exchangeProducts as $candidate)@if($candidate->id !== $productId && (float) $candidate->weight_kg === (float) $product->weight_kg)<option value="{{ $candidate->id }}" @selected((int) ($exchange['returned_product_id'] ?? 0) === $candidate->id)>{{ $candidate->label }}</option>@endif @endforeach</select></label>
                                                            <label>Quantidade<input type="number" name="exchanges[{{ $exchangeIndex }}][quantity]" data-closure-cross-qty min="1" max="{{ $balance }}" value="{{ $exchange['quantity'] ?? 1 }}" required></label>
                                                            <button type="button" class="smallbtn danger" data-closure-cross-remove aria-label="Remover troca">Remover</button>
                                                        </div>
                                                    @endif
                                                @endforeach
                                            @endif
                                        </div>
                                        <button type="button" class="small-link" data-closure-cross-add>Adicionar troca de modelo</button>
                                        <template data-closure-cross-template><div class="daily-closure-cross-row" data-closure-cross-row>
                                            <input type="hidden" name="exchanges[__INDEX__][sold_product_id]" value="{{ $productId }}">
                                            <label>Vazia recebida<select name="exchanges[__INDEX__][returned_product_id]" required><option value="">Selecione o modelo</option>@foreach($exchangeProducts as $candidate)@if($candidate->id !== $productId && (float) $candidate->weight_kg === (float) $product->weight_kg)<option value="{{ $candidate->id }}">{{ $candidate->label }}</option>@endif @endforeach</select></label>
                                            <label>Quantidade<input type="number" name="exchanges[__INDEX__][quantity]" data-closure-cross-qty min="1" max="{{ $balance }}" value="1" required></label>
                                            <button type="button" class="smallbtn danger" data-closure-cross-remove aria-label="Remover troca">Remover</button>
                                        </div></template>
                                    </div>
                                @endif
                                @if($emptyBalance > 0)
                                    <label class="daily-closure-old-empties">Vazias que já estavam na banca e regressaram<input aria-label="Vazias já na banca a devolver de {{ $product?->label }} para {{ $stand->name }}" type="number" name="lines[{{ $productId }}][empty_stock_return]" data-closure-empty-stock-return min="0" max="{{ $emptyBalance }}" inputmode="numeric" value="{{ $isOldForm ? old("lines.{$productId}.empty_stock_return", $emptyBalance) : $emptyBalance }}" required></label>
                                @else
                                    <input type="hidden" name="lines[{{ $productId }}][empty_stock_return]" data-closure-empty-stock-return value="0">
                                @endif
                                <div class="daily-closure-product-prices"><span>Gás: {{ number_format($product?->unit_price ?? 0, 2, ',', '.') }} MT</span>@if((float) ($product?->unit_no_exchange_price ?? 0) > 0)<span>Botija com gás: {{ number_format($product->unit_no_exchange_price, 2, ',', '.') }} MT</span>@endif</div>
                            </fieldset>
                        @endforeach
                    </div>
                    <div class="daily-closure-sale-values" aria-label="Valores das vendas neste fecho">
                        <article><span>Já registado na banca</span><strong>{{ number_format($digitalSales->sum('total_cents') / 100, 2, ',', '.') }} MT</strong><small>Vendas confirmadas neste fecho</small></article>
                        <article><span>Venda de gás · papel</span><strong data-closure-exchange-value>0,00 MT</strong><small>Vazias do mesmo modelo ou trocadas</small></article>
                        <article><span>Venda de botija com gás · papel</span><strong data-closure-noexchange-value>0,00 MT</strong><small>Sem entrega de botija vazia</small></article>
                        <article><span>Total vendido</span><strong data-closure-total-value>0,00 MT</strong><small>Digital e papel, sem duplicar</small></article>
                    </div>
                    <p class="daily-closure-balance-message" data-closure-balance-message role="status"></p>
                    <p class="muted">As botijas não devolvidas permanecem alocadas à banca e podem ser regularizadas num fecho posterior. Indique o motivo da diferença.</p>
                    <div class="fields daily-closure-notes">
                        <label data-closure-difference>Motivo das botijas por devolver <span class="muted">(obrigatório se ficarem cheias ou vazias na banca)</span><input name="difference_reason" maxlength="1000" value="{{ $isOldForm ? old('difference_reason') : '' }}" placeholder="Ex.: 2 botijas ainda não chegaram ao armazém"></label>
                        <label>Observação <span class="muted">(opcional)</span><input name="note" maxlength="1000" value="{{ $isOldForm ? old('note') : '' }}"></label>
                    </div>
                    <button type="submit">Registar fecho de {{ $stand->name }}</button>
                </form>
            @endif
        </section>
        </dialog>
    @endforeach
</div>

<dialog class="sale-confirm-dialog" data-closure-confirm-dialog aria-labelledby="closure-confirm-title" aria-describedby="closure-confirm-message">
    <div class="sale-confirm-dialog-content">
        <span class="section-eyebrow">Confirmação do fecho</span>
        <h2 id="closure-confirm-title">Confirmar fecho diário</h2>
        <p id="closure-confirm-message">Deseja continuar e registar este fecho?</p>
        <dl class="sale-confirm-details">
            <div><dt>Banca</dt><dd data-closure-confirm-stand></dd></div>
            <div><dt>Dia</dt><dd data-closure-confirm-date></dd></div>
            <div><dt>Cheias devolvidas</dt><dd data-closure-confirm-full></dd></div>
            <div><dt>Vazias recebidas</dt><dd data-closure-confirm-empty></dd></div>
            <div><dt>Trocas entre modelos</dt><dd data-closure-confirm-cross></dd></div>
            <div><dt>Vendidas sem troca</dt><dd data-closure-confirm-noexchange></dd></div>
            <div class="sale-confirm-total-row"><dt>Total das vendas</dt><dd data-closure-confirm-total></dd></div>
        </dl>
        <div class="sale-confirm-actions">
            <button type="button" class="sale-confirm-back" data-closure-confirm-cancel autofocus>Cancelar</button>
            <button type="button" class="sale-confirm-submit" data-closure-confirm-continue>Continuar e registar</button>
        </div>
    </div>
</dialog>

<section class="panel">
    <h2>Histórico de fechos</h2>
    <form method="get" action="{{ route('daily-closings.index') }}" class="daily-closure-date-form daily-closure-history-filter">
        <input type="hidden" name="date" value="{{ $date }}">
        @if($locationId)<input type="hidden" name="location_id" value="{{ $locationId }}">@endif
        <label>Dia do histórico<input type="date" name="history_date" max="{{ now()->toDateString() }}" value="{{ $historyDate }}" required></label>
        <button type="submit">Ver histórico</button>
    </form>
    <div class="tablewrap"><table>
        <thead><tr><th>Dia</th><th>Posto de Venda</th><th>Produtos</th><th class="num">Enviadas</th><th class="num">Botijas Cheias</th><th class="num">Vazias da banca devolvidas</th><th class="num">Já vendidas na banca</th><th class="num">Vendidas no fecho</th><th class="num">Venda de botija com gás</th><th class="num">Em dívida</th><th class="num">Valor total</th><th>Registado por</th><th>Ações</th></tr></thead>
        <tbody>@forelse($history as $closure)<tr>
            <td>{{ $closure->business_date->format('d/m/Y') }}@if($closure->cancelled_at)<small class="sale-date">Cancelado</small>@endif</td>
            <td>{{ $closure->location?->name ?? '—' }}</td>
            <td><div class="sale-lines">@foreach($closure->items as $item)<div>{{ $item->product?->label ?? 'Produto removido' }}</div>@endforeach @foreach($closure->exchanges as $exchange)<div>Troca: {{ $exchange->soldProduct?->label ?? 'Produto removido' }} → {{ $exchange->returnedProduct?->label ?? 'Produto removido' }} vazia ({{ $exchange->quantity }})</div>@endforeach</div></td>
            <td class="num">{{ number_format($closure->items->sum('sent_quantity'), 0, ',', '.') }}</td>
            <td class="num">{{ number_format($closure->items->sum('full_return_quantity'), 0, ',', '.') }}</td>
            <td class="num">{{ number_format($closure->items->sum('empty_stock_return_quantity'), 0, ',', '.') }}</td>
            <td class="num">{{ number_format($closure->items->sum('digital_sold_quantity'), 0, ',', '.') }}</td>
            <td class="num">{{ number_format($closure->items->sum('sold_quantity'), 0, ',', '.') }}</td>
            <td class="num">{{ number_format($closure->items->sum('no_exchange_quantity') + $closure->items->sum('digital_no_exchange_quantity'), 0, ',', '.') }}</td>
            <td class="num">@foreach($closure->items as $item)@php($debt = $item->debt_after_quantity ?? max(0, $item->sent_quantity - $item->full_return_quantity - $item->sold_quantity))@if($debt > 0)<div>{{ $item->product?->label ?? 'Produto #'.$item->product_id }}: {{ $debt }}</div>@endif @endforeach @if($closure->difference_reason)<details><summary>Motivo</summary><p>{{ $closure->difference_reason }}</p></details>@endif</td>
            <td class="num">{{ number_format($closure->items->sum(fn ($item) => (float) $item->digital_sales_total + $item->empty_return_quantity * (float) $item->unit_price + $item->no_exchange_quantity * (float) $item->no_exchange_unit_price + $closure->exchanges->where('sold_product_id', $item->product_id)->sum('quantity') * (float) $item->unit_price), 2, ',', '.') }} MT</td>
            <td>{{ $closure->createdBy?->name ?? '—' }}</td>
            <td>
                @if(!$closure->cancelled_at)<form method="post" action="{{ route('daily-closings.cancel', $closure) }}">@csrf
                    <input name="cancellation_reason" maxlength="500" placeholder="Motivo obrigatório" aria-label="Motivo do cancelamento do fecho" required>
                    <button class="smallbtn danger" type="submit">Cancelar fecho</button>
                </form>@elseif($closure->cancellation_reason)<details><summary>Motivo</summary><p>{{ $closure->cancellation_reason }}</p></details>@endif
            </td>
        </tr>@empty<tr><td colspan="13" class="muted">Não há fechos registados para este dia.</td></tr>@endforelse</tbody>
    </table></div>
    @if($history->hasPages())<nav class="history-pages" aria-label="Páginas dos fechos">@if($history->previousPageUrl())<a href="{{ $history->previousPageUrl() }}">← Anterior</a>@endif<span>Página {{ $history->currentPage() }} de {{ $history->lastPage() }}</span>@if($history->nextPageUrl())<a href="{{ $history->nextPageUrl() }}">Próxima →</a>@endif</nav>@endif
</section>
@endsection
@push('scripts')
<script>
const closureConfirmDialog = document.querySelector('[data-closure-confirm-dialog]');
let pendingClosureForm = null;
let confirmedClosureForm = null;
closureConfirmDialog.querySelector('[data-closure-confirm-cancel]').addEventListener('click', () => closureConfirmDialog.close());
closureConfirmDialog.querySelector('[data-closure-confirm-continue]').addEventListener('click', () => {
    if (!pendingClosureForm) return;
    const form = pendingClosureForm;
    confirmedClosureForm = form;
    closureConfirmDialog.close();
    form.requestSubmit();
    if (confirmedClosureForm === form) confirmedClosureForm = null;
});
closureConfirmDialog.addEventListener('close', () => {
    if (pendingClosureForm && confirmedClosureForm !== pendingClosureForm) {
        pendingClosureForm.querySelector('button[type="submit"]')?.focus();
    }
    pendingClosureForm = null;
});
const dailyClosureDialog = document.querySelector('[data-daily-closure-dialog]');
if (dailyClosureDialog) {
    const selectedClosureCard = document.querySelector('[data-closure-card][aria-current="true"]');
    const openDailyClosureDialog = () => {
        if (!dailyClosureDialog.open) dailyClosureDialog.showModal();
    };
    openDailyClosureDialog();
    selectedClosureCard?.addEventListener('click', event => {
        event.preventDefault();
        openDailyClosureDialog();
    });
    dailyClosureDialog.querySelector('[data-daily-closure-close]').addEventListener('click', () => dailyClosureDialog.close());
    dailyClosureDialog.addEventListener('click', event => {
        if (event.target === dailyClosureDialog) dailyClosureDialog.close();
    });
    dailyClosureDialog.addEventListener('close', () => selectedClosureCard?.focus());
}
document.querySelectorAll('[data-daily-closure-form]').forEach(form => {
    const rows = [...form.querySelectorAll('[data-closure-line]')];
    const reason = form.querySelector('[data-closure-difference]');
    const reasonInput = reason.querySelector('input');
    const message = form.querySelector('[data-closure-balance-message]');
    const submit = form.querySelector('button[type="submit"]');
    const clamp = (value, maximum) => Math.max(0, Math.min(maximum, Math.trunc(Number(value) || 0)));
    let exchangeIndex = 1000;
    const crossInputs = row => [...row.querySelectorAll('[data-closure-cross-qty]')];
    const crossQuantity = row => crossInputs(row).reduce((total, input) => total + (Number(input.value) || 0), 0);
    const money = cents => `${new Intl.NumberFormat('pt-MZ', {minimumFractionDigits: 2, maximumFractionDigits: 2}).format(cents / 100)} MT`;
    const update = () => {
        let withExchange = 0;
        let withoutExchange = 0;
        let missing = 0;
        let emptyMissing = 0;
        rows.forEach(row => {
            const balance = Number(row.dataset.balance);
            const fullInput = row.querySelector('[data-closure-full]');
            const emptyInput = row.querySelector('[data-closure-empty]');
            const noExchangeInput = row.querySelector('[data-closure-noexchange]');
            const emptyStockInput = row.querySelector('[data-closure-empty-stock-return]');
            const empty = clamp(emptyInput.value, balance);
            emptyInput.value = String(empty);
            let remaining = balance - empty;
            const noExchange = noExchangeInput ? clamp(noExchangeInput.value, remaining) : 0;
            if (noExchangeInput) noExchangeInput.value = String(noExchange);
            remaining -= noExchange;
            crossInputs(row).forEach(input => {
                input.max = String(remaining);
                input.value = String(clamp(input.value, remaining));
                remaining -= Number(input.value);
            });
            const full = clamp(fullInput.value, remaining);
            fullInput.value = String(full);
            fullInput.max = String(remaining);
            const emptyStockReturn = clamp(emptyStockInput.value, Number(row.dataset.emptyBalance));
            emptyStockInput.value = String(emptyStockReturn);
            const difference = Number(row.dataset.balance) - full - empty - noExchange - crossQuantity(row);
            missing += Math.max(0, difference);
            emptyMissing += Math.max(0, Number(row.dataset.emptyBalance) - emptyStockReturn);
            withExchange += (empty + crossQuantity(row)) * Math.round(Number(row.dataset.exchangePrice) * 100);
            withoutExchange += noExchange * Math.round(Number(row.dataset.noexchangePrice) * 100);
        });
        form.querySelector('[data-closure-exchange-value]').textContent = money(withExchange);
        form.querySelector('[data-closure-noexchange-value]').textContent = money(withoutExchange);
        form.querySelector('[data-closure-total-value]').textContent = money(withExchange + withoutExchange + Number(form.dataset.digitalTotalCents || 0));
        reason.hidden = missing === 0 && emptyMissing === 0;
        reasonInput.required = missing > 0 || emptyMissing > 0;
        submit.disabled = false;
        message.className = `daily-closure-balance-message ${missing || emptyMissing ? 'is-debt' : 'is-clear'}`;
        const pending = [
            missing > 0 ? `${missing} ${missing === 1 ? 'cheia' : 'cheias'}` : null,
            emptyMissing > 0 ? `${emptyMissing} ${emptyMissing === 1 ? 'vazia' : 'vazias'}` : null,
        ].filter(Boolean);
        message.textContent = pending.length
            ? `${pending.join(' e ')} por devolver. Indique o motivo da diferença.`
            : 'Conferência completa: as vendas e as botijas devolvidas correspondem ao saldo da banca.';
    };
    rows.forEach(row => {
        row.dataset.previousEmpty = row.querySelector('[data-closure-empty]').value || '0';
        row.dataset.previousNoexchange = row.querySelector('[data-closure-noexchange]')?.value || '0';
        row.dataset.previousCross = String(crossQuantity(row));
    });
    form.querySelectorAll('[data-closure-cross-add]').forEach(button => button.addEventListener('click', () => {
        const row = button.closest('[data-closure-line]');
        const balance = Number(row.dataset.balance);
        const used = Number(row.querySelector('[data-closure-full]').value) + Number(row.querySelector('[data-closure-empty]').value)
            + Number(row.querySelector('[data-closure-noexchange]')?.value || 0) + crossQuantity(row);
        if (used >= balance && Number(row.querySelector('[data-closure-full]').value) === 0) return;
        const template = row.querySelector('[data-closure-cross-template]');
        row.querySelector('[data-closure-cross-list]').insertAdjacentHTML('beforeend', template.innerHTML.replaceAll('__INDEX__', String(exchangeIndex++)));
        row.querySelector('[data-closure-full]').value = String(Math.max(0, Number(row.querySelector('[data-closure-full]').value) - 1));
        row.dataset.previousCross = String(crossQuantity(row));
        update();
        row.querySelector('[data-closure-cross-list] [data-closure-cross-row]:last-child select')?.focus();
    }));
    form.addEventListener('input', event => {
        const row = event.target.closest('[data-closure-line]');
        if (row && event.target.matches('[data-closure-empty], [data-closure-noexchange], [data-closure-cross-qty]')) {
            const fullInput = row.querySelector('[data-closure-full]');
            const balance = Number(row.dataset.balance);
            const emptyInput = row.querySelector('[data-closure-empty]');
            const noExchangeInput = row.querySelector('[data-closure-noexchange]');
            const previousTotal = Number(fullInput.value || 0)
                + Number(row.dataset.previousEmpty || 0)
                + Number(row.dataset.previousNoexchange || 0);
            const previousWithCross = previousTotal + Number(row.dataset.previousCross || 0);
            if (event.target === emptyInput) emptyInput.value = String(clamp(emptyInput.value, balance - clamp(noExchangeInput?.value, balance)));
            if (event.target === noExchangeInput) noExchangeInput.value = String(clamp(noExchangeInput.value, balance - clamp(emptyInput.value, balance)));
            const empty = Number(emptyInput.value || 0);
            const noExchange = Number(noExchangeInput?.value || 0);
            fullInput.value = String(Math.max(0, Math.min(balance, previousWithCross) - empty - noExchange - crossQuantity(row)));
            row.dataset.previousEmpty = String(empty);
            row.dataset.previousNoexchange = String(noExchange);
            row.dataset.previousCross = String(crossQuantity(row));
        }
        update();
    });
    form.addEventListener('click', event => {
        const button = event.target.closest('[data-closure-cross-remove]');
        if (!button) return;
        const row = button.closest('[data-closure-line]');
        const removed = Number(button.closest('[data-closure-cross-row]').querySelector('[data-closure-cross-qty]').value) || 0;
        button.closest('[data-closure-cross-row]').remove();
        row.querySelector('[data-closure-full]').value = String(Number(row.querySelector('[data-closure-full]').value) + removed);
        row.dataset.previousCross = String(crossQuantity(row));
        update();
    });
    form.addEventListener('submit', event => {
        if (confirmedClosureForm === form) {
            confirmedClosureForm = null;
            submit.disabled = true;
            return;
        }
        event.preventDefault();
        pendingClosureForm = form;
        const sum = selector => rows.reduce((total, row) => total + (Number(row.querySelector(selector)?.value) || 0), 0);
        closureConfirmDialog.querySelector('[data-closure-confirm-stand]').textContent = form.dataset.standName;
        closureConfirmDialog.querySelector('[data-closure-confirm-date]').textContent = form.dataset.businessDate;
        closureConfirmDialog.querySelector('[data-closure-confirm-full]').textContent = sum('[data-closure-full]');
        closureConfirmDialog.querySelector('[data-closure-confirm-empty]').textContent = sum('[data-closure-empty]');
        closureConfirmDialog.querySelector('[data-closure-confirm-cross]').textContent = rows.reduce((total, row) => total + crossQuantity(row), 0);
        closureConfirmDialog.querySelector('[data-closure-confirm-noexchange]').textContent = sum('[data-closure-noexchange]');
        closureConfirmDialog.querySelector('[data-closure-confirm-total]').textContent = form.querySelector('[data-closure-total-value]').textContent;
        closureConfirmDialog.showModal();
    });
    update();
});
</script>
@endpush
