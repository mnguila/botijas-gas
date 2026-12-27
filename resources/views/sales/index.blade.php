@extends('layouts.app')
@section('title', $pageChannel === 'unit' ? 'Venda por unidade' : ($pageChannel === 'wholesale' ? 'Venda a grosso' : 'Vendas'))
@section('content')

<div class="operation-grid {{ $canWholesale && $canUnit ? '' : 'operation-grid-single' }}">
    @if(! $canWholesale && ! $canUnit)
        <section class="panel"><p class="muted">Não tem permissão para este tipo de venda ou o posto atribuído não permite esta operação.</p></section>
    @endif
    @if($canWholesale)
    <section class="panel operation-panel">
        <span class="operation-label">01 · Camiões</span><h2>Venda a grosso</h2>
        <p class="muted">O carregamento desconta imediatamente o estoque central e regista uma venda pelo preço de revendedor.</p>
        @if($sellableProducts->isEmpty())<p class="muted">Ainda não há produtos disponíveis para venda. Defina os preços em Produtos.</p>@endif
        <form method="post" action="{{ route('sales.wholesale') }}" data-sale-confirm="Venda a grosso">@csrf
            <input type="hidden" name="form_type" value="wholesale">
            <div class="fields">
                <label>Data da venda<input type="date" name="sale_date" max="{{ today()->toDateString() }}" value="{{ old('form_type') === 'wholesale' ? old('sale_date', today()->toDateString()) : today()->toDateString() }}" required></label>
                @if(! $assignedPoint)
                    <label class="field-wide">Armazém de origem<select name="location_id" required><option value="">Selecione o armazém</option>@foreach($warehouses as $warehouse)<option value="{{ $warehouse->id }}" @selected(old('form_type') === 'wholesale' && old('location_id') == $warehouse->id)>{{ $warehouse->name }}</option>@endforeach</select></label>
                @endif
                <label>Matrícula do camião<input name="truck_plate" maxlength="30" value="{{ old('truck_plate', $assignedPoint?->plate) }}" placeholder="Ex.: ABC-123-MP" @readonly($assignedPoint?->plate) required></label>
                <label>Nome do motorista<input name="driver_name" maxlength="100" value="{{ old('driver_name') }}" required></label>
                <label class="field-wide">Cliente<select name="customer_id"><option value="" data-discount="0">Cliente genérico</option>@foreach($customers as $customer)<option value="{{ $customer->id }}" data-discount="{{ $customer->wholesale_discount }}" data-discount-products="{{ $customer->wholesale_discount_all_products ? 'all' : $customer->discountProducts->pluck('id')->join(',') }}" @selected(old('form_type') === 'wholesale' && old('customer_id') == $customer->id)>{{ $customer->name }}@if($customer->nuit) · NUIT {{ $customer->nuit }}@endif</option>@endforeach</select></label>
            </div>
            <div class="sale-items-heading"><strong>Produtos da venda a grosso</strong><small>Adicione cada tipo de botija com a respectiva quantidade. Todos ficarão na mesma venda e guia.</small></div>
            <div class="sale-items" data-sale-items>
                @foreach(old('form_type') === 'wholesale' ? old('items', [['product_id' => '', 'quantity' => '']]) : [['product_id' => '', 'quantity' => '']] as $index => $item)
                <div class="sale-item-row" data-sale-item>
                    <div class="sale-product-field"><span>Produto</span><select name="items[{{ $index }}][product_id]" data-item-product aria-label="Produto da venda a grosso" required><option value="">Selecione um produto</option>@foreach($sellableProducts as $product)<option value="{{ $product->id }}" data-price="{{ $product->reseller_price }}" @selected(($item['product_id'] ?? '') == $product->id)>{{ $product->label }} · {{ number_format($product->reseller_price, 2, ',', '.') }} MT</option>@endforeach</select></div>
                    <label>Quantidade<input type="number" name="items[{{ $index }}][quantity]" data-item-quantity min="1" max="1000000000" value="{{ $item['quantity'] ?? '' }}" required></label>
                    <button type="button" class="item-remove" data-remove-item aria-label="Remover item">×</button>
                </div>
                @endforeach
            </div>
            <div class="sale-add-toolbar"><button type="button" class="item-add" data-add-item @disabled($sellableProducts->count() < 2)>+ Adicionar produto à mesma venda</button><span data-sale-item-count aria-live="polite">1 produto nesta venda</span></div>
            @if($sellableProducts->count() < 2)<p class="muted sale-add-help">Para adicionar vários tipos, defina os preços de outro produto no catálogo.</p>@endif
            <div class="sale-form-total"><span>Total previsto</span><strong data-sale-total>0,00 MT</strong></div>
            <p class="muted" data-wholesale-discount-note>Cliente genérico: sem desconto.</p>
            <label class="field-wide">Observação <span class="muted">(opcional)</span><input name="note" maxlength="255" value="{{ old('form_type') === 'wholesale' ? old('note') : '' }}"></label>
            @if(auth()->user()->hasPermission('documents.print'))<label class="check guide-option"><input type="checkbox" name="generate_delivery_guide" value="1" @checked(old('generate_delivery_guide'))>Gerar guia de entrega em PDF após registar</label>@endif
            <br><button type="submit" @disabled($sellableProducts->isEmpty() || (! $assignedPoint && $warehouses->isEmpty()))>Registar venda a grosso</button>
        </form>
    </section>
    @endif

    @if($canUnit)
    <section class="panel operation-panel">
        <span class="operation-label">02 · Unidade</span><h2>Vendas por unidade</h2>
        <p class="muted">As vendas na banca descontam o saldo alocado. As vendas no armazém central descontam diretamente o estoque central.</p>
        <form method="post" action="{{ route('sales.unit') }}" data-sale-confirm="Venda por unidade">@csrf
            <input type="hidden" name="form_type" value="unit">
            <div class="fields">
                <label>Data da venda<input type="date" name="sale_date" max="{{ today()->toDateString() }}" value="{{ old('form_type') === 'unit' ? old('sale_date', today()->toDateString()) : today()->toDateString() }}" required></label>
                <label>Local de venda<select name="location_id" required><option value="">Selecione o local</option>@foreach($stands as $stand)<option value="{{ $stand->id }}" @selected((old('form_type') === 'unit' ? old('location_id') : $assignedPoint?->id) == $stand->id)>{{ $stand->name }}</option>@endforeach</select></label>
                <label>Cliente<select name="customer_id"><option value="">Cliente genérico</option>@foreach($customers as $customer)<option value="{{ $customer->id }}" @selected(old('form_type') === 'unit' && old('customer_id') == $customer->id)>{{ $customer->name }}@if($customer->nuit) · NUIT {{ $customer->nuit }}@endif</option>@endforeach</select></label>
            </div>
            <div class="sale-items-heading"><strong>Botijas vendidas por unidade</strong></div>
            <div class="sale-items" data-sale-items>
                @foreach(old('form_type') === 'unit' ? old('items', [['product_id' => '', 'quantity' => '', 'sale_mode' => 'exchange']]) : [['product_id' => '', 'quantity' => '', 'sale_mode' => 'exchange']] as $index => $item)
                <div class="sale-item-row sale-item-row-unit" data-sale-item>
                    <div class="sale-product-field"><span>Produto</span><select name="items[{{ $index }}][product_id]" data-item-product aria-label="Produto da venda por unidade" required><option value="">Selecione um produto</option>@foreach($sellableProducts as $product)<option value="{{ $product->id }}" data-price="{{ $product->unit_price }}" data-no-exchange-price="{{ $product->unit_no_exchange_price }}" @selected(($item['product_id'] ?? '') == $product->id)>{{ $product->label }}</option>@endforeach</select></div>
                    <label>Tipo de venda<select name="items[{{ $index }}][sale_mode]" data-item-sale-mode><option value="exchange" @selected(($item['sale_mode'] ?? 'exchange') === 'exchange')>Venda de gás</option><option value="no_exchange" @selected(($item['sale_mode'] ?? '') === 'no_exchange')>Venda de botija com gás</option></select></label>
                    <label>Quantidade<input type="number" name="items[{{ $index }}][quantity]" data-item-quantity min="1" max="1000000000" value="{{ $item['quantity'] ?? '' }}" required></label>
                    <button type="button" class="item-remove" data-remove-item aria-label="Remover item">×</button>
                </div>
                @endforeach
            </div>
            <div class="sale-add-toolbar"><button type="button" class="item-add" data-add-item @disabled($sellableProducts->count() < 2)>+ Adicionar outro tipo de botija</button><span data-sale-item-count aria-live="polite">1 produto nesta venda</span></div>
            <div class="sale-form-total"><span>Total previsto</span><strong data-sale-total>0,00 MT</strong></div>
            <label class="field-wide">Observação <span class="muted">(opcional)</span><input name="note" maxlength="255" value="{{ old('form_type') === 'unit' ? old('note') : '' }}"></label>
            <br><button type="submit" @disabled($sellableProducts->isEmpty() || $stands->isEmpty())>Registar venda por unidade</button>
        </form>
        @if(auth()->user()->hasPermission('sales.closings.manage'))
            <p class="sale-closing-link"><a class="small-link" href="{{ route('daily-closings.index') }}">Abrir fecho diário das bancas →</a></p>
        @endif
    </section>
    @endif
</div>

<dialog class="sale-confirm-dialog" data-sale-confirm-dialog aria-labelledby="sale-confirm-title" aria-describedby="sale-confirm-message">
    <div class="sale-confirm-dialog-content">
        <span class="section-eyebrow">Confirmação da venda</span>
        <h2 id="sale-confirm-title">Confirmar venda</h2>
        <p id="sale-confirm-message" data-sale-confirm-message></p>
        <dl class="sale-confirm-details">
            <div><dt>Data da venda</dt><dd data-sale-confirm-date></dd></div>
            <div><dt>Cliente</dt><dd data-sale-confirm-customer></dd></div>
            <div data-sale-confirm-discount-row hidden><dt>Desconto por botija</dt><dd data-sale-confirm-discount></dd></div>
            <div class="sale-confirm-destination-row"><dt>Destino / posto</dt><dd data-sale-confirm-destination></dd></div>
            <div class="sale-confirm-total-row"><dt>Total previsto</dt><dd data-sale-confirm-total></dd></div>
        </dl>
        <div class="sale-confirm-actions">
            <button type="button" class="sale-confirm-back" data-sale-confirm-back autofocus>Voltar e corrigir</button>
            <button type="button" class="sale-confirm-submit" data-sale-confirm-submit>Confirmar venda</button>
        </div>
    </div>
</dialog>

<dialog class="sale-confirm-dialog" data-damaged-return-dialog aria-labelledby="damaged-return-title" aria-describedby="damaged-return-description">
    <form method="post" class="sale-confirm-dialog-content" data-damaged-return-form>@csrf
        <span class="section-eyebrow">Devolução de botija avariada</span>
        <h2 id="damaged-return-title">Troca ou reembolso</h2>
        <p id="damaged-return-description" data-damaged-return-description></p>
        <label class="cancel-sale-reason">Quantidade devolvida
            <input type="number" name="quantity" min="1" max="1" value="1" required data-damaged-return-quantity>
        </label>
        <label class="cancel-sale-reason">Descrição da avaria
            <textarea name="reason" rows="3" maxlength="500" required data-damaged-return-reason></textarea>
        </label>
        <p class="muted">O sistema trocará as botijas disponíveis no mesmo local e registará o reembolso das restantes pelo preço da venda original.</p>
        <div class="sale-confirm-actions">
            <button type="button" class="sale-confirm-back" data-damaged-return-close>Voltar</button>
            <button type="submit" class="sale-confirm-submit">Confirmar devolução</button>
        </div>
    </form>
</dialog>

<dialog class="sale-confirm-dialog" data-cancel-sale-dialog aria-labelledby="cancel-sale-title" aria-describedby="cancel-sale-description">
    <form method="post" class="sale-confirm-dialog-content" data-cancel-sale-form>@csrf
        <input type="hidden" name="cancel_sale_id" data-cancel-sale-id>
        <span class="section-eyebrow">Histórico de vendas</span>
        <h2 id="cancel-sale-title">Cancelar venda</h2>
        <p id="cancel-sale-description" data-cancel-sale-description></p>
        <label class="cancel-sale-reason">Motivo do cancelamento
            <textarea name="cancellation_reason" rows="4" maxlength="500" required data-cancel-sale-reason>{{ old('cancellation_reason') }}</textarea>
        </label>
        <div class="sale-confirm-actions">
            <button type="button" class="sale-confirm-back" data-cancel-sale-close>Voltar</button>
            <button type="submit" class="sale-confirm-submit">Confirmar cancelamento</button>
        </div>
    </form>
</dialog>

<section class="panel">
    <h2>Histórico de vendas{{ $pageChannel === 'unit' ? ' por unidade' : ($pageChannel === 'wholesale' ? ' a grosso' : '') }}</h2>
    <div class="tablewrap"><table>
        <thead><tr><th>Data</th><th>Produtos</th><th class="num">Botijas</th><th class="num">Total</th></tr></thead>
        <tbody>@forelse($orders as $order)
        @php($orderQuantity = $order->items->sum(fn ($item) => $item->quantity - $item->refunded_quantity))
        @php($orderTotal = $order->items->sum(fn ($item) => ($item->quantity - $item->refunded_quantity) * $item->unit_price))
        @php($hasReturns = $order->items->contains(fn ($item) => $item->damageEvents->isNotEmpty()))
        @php($orderNumber = str_pad((string) $order->items->min('id'), 6, '0', STR_PAD_LEFT))
        @php($confirmedClosure = $order->channel === 'unit' ? $confirmedClosures->get($order->location_id.'|'.$order->sold_at->toDateString()) : null)
        <tr>
            <td><strong>#{{ $orderNumber }}</strong><small class="sale-date">{{ $order->sold_at->format('d/m/Y H:i') }}</small></td>
            <td><div class="sale-lines">@foreach($order->items as $item)<div><strong>{{ $item->product?->label ?? 'Produto removido #'.$item->product_id }}</strong></div>@endforeach</div>
                <details class="sale-history-details"><summary>Detalhes e ações</summary>
                    <p><strong>Tipo:</strong> {{ $order->channel === 'wholesale' ? 'Grosso' : 'Unidade' }}</p>
                    <p><strong>Cliente:</strong> {{ $order->customer?->name ?? 'Cliente genérico' }}@if($order->customer?->nuit) · NUIT {{ $order->customer->nuit }}@endif</p>
                    <p><strong>Destino / posto:</strong> @if($order->channel === 'wholesale'){{ $order->truck_plate }} · {{ $order->driver_name }}@if($order->location) · Origem: {{ $order->location->name }}@endif @else{{ $order->location?->name ?? '—' }}@endif</p>
                    <p><strong>Registado por:</strong> {{ $order->createdBy?->name ?? '—' }}</p>
                    <p><strong>Registado em:</strong> {{ $order->created_at->format('d/m/Y H:i') }}</p>
                    @foreach($order->items as $item)
                        <p>{{ $item->product?->label ?? 'Produto removido #'.$item->product_id }}: {{ number_format($item->quantity - $item->refunded_quantity, 0, ',', '.') }} × {{ number_format($item->unit_price, 2, ',', '.') }} MT @if($order->channel === 'unit') · {{ $item->empty_product_id ? 'Venda de gás' : 'Venda de botija com gás' }} @endif @if($item->unit_discount > 0) · Desconto: {{ number_format($item->unit_discount, 2, ',', '.') }} MT por botija @endif</p>
                        @if($item->refunded_quantity > 0)<p>{{ number_format($item->refunded_quantity, 0, ',', '.') }} reembolsadas</p>@endif
                        @foreach($item->damageEvents as $event)<p>{{ $event->kind === 'exchange' ? 'Troca' : 'Reembolso' }} de {{ $event->quantity }} · {{ $event->reason }}</p>@endforeach
                        @if($item->product && !$order->cancelled_at && !$confirmedClosure && !$order->dailyClosure && $item->quantity > $item->refunded_quantity && ($order->channel === 'wholesale' ? $canWholesale : $canUnit))<button type="button" class="smallbtn" data-damaged-return data-return-url="{{ route('sales.return', $item) }}" data-return-product="{{ $item->product->label }}" data-return-max="{{ $item->quantity - $item->refunded_quantity }}">Troca / reembolso</button>@endif
                    @endforeach
                    @if(!$order->cancelled_at && $order->items->isNotEmpty())<div class="table-actions">@if($order->channel === 'wholesale' && auth()->user()->hasPermission('documents.print'))<a class="small-link" href="{{ route('sales.delivery-guide', $order->items->first()) }}">Guia PDF</a>@endif @if($confirmedClosure || $order->dailyClosure)@if(auth()->user()->hasPermission('sales.closings.manage'))<a class="small-link" href="{{ route('daily-closings.index', ['date' => ($confirmedClosure ?? $order->dailyClosure)->business_date->toDateString(), 'location_id' => $order->location_id]) }}">Ver fecho</a>@else<span class="muted">Fecho confirmado</span>@endif @elseif(!$hasReturns)<button class="smallbtn danger" type="button" data-cancel-sale data-cancel-url="{{ route('sales.cancel', $order->items->first()) }}" data-cancel-id="{{ $order->items->first()->id }}" data-cancel-number="{{ $orderNumber }}" data-cancel-quantity="{{ $orderQuantity }}">Cancelar</button>@endif</div>@elseif($order->cancelled_at)<div class="cancel-sale-details"><strong>Motivo do cancelamento:</strong><p>{{ $order->cancellation_reason ?? 'Motivo não registado anteriormente.' }}</p></div>@endif
                </details>
            </td>
            <td class="num">{{ number_format($orderQuantity, 0, ',', '.') }}</td>
            <td class="num"><strong>{{ number_format($orderTotal, 2, ',', '.') }} MT</strong></td>
        </tr>@empty<tr><td colspan="4" class="muted">Ainda não há vendas.</td></tr>@endforelse</tbody>
    </table></div>
    @if($orders->hasPages())<nav class="history-pages" aria-label="Páginas das vendas">@if($orders->previousPageUrl())<a href="{{ $orders->previousPageUrl() }}">← Anterior</a>@endif<span>Página {{ $orders->currentPage() }} de {{ $orders->lastPage() }}</span>@if($orders->nextPageUrl())<a href="{{ $orders->nextPageUrl() }}">Próxima →</a>@endif</nav>@endif
</section>
@endsection
@push('scripts')
<script>
document.querySelectorAll('[data-sale-items]').forEach(list => {
    const form = list.closest('form');
    const add = form.querySelector('[data-add-item]');
    const count = form.querySelector('[data-sale-item-count]');
    const total = form.querySelector('[data-sale-total]');
    const customerSelect = form.querySelector('[name="customer_id"]');
    const discountNote = form.querySelector('[data-wholesale-discount-note]');
    const rows = () => [...list.querySelectorAll('[data-sale-item]')];
    let searchIndex = 0;
    const setupProductSearch = row => {
        const field = row.querySelector('.sale-product-field');
        const select = row.querySelector('[data-item-product]');
        const search = document.createElement('input');
        const results = document.createElement('div');
        const listId = `sale-product-options-${form.querySelector('[name="form_type"]').value}-${searchIndex++}`;
        search.type = 'search';
        search.placeholder = 'Escreva o nome do produto';
        search.autocomplete = 'off';
        search.required = true;
        search.setAttribute('aria-label', 'Pesquisar produto');
        search.setAttribute('role', 'combobox');
        search.setAttribute('aria-autocomplete', 'list');
        search.setAttribute('aria-controls', listId);
        search.setAttribute('aria-expanded', 'false');
        results.id = listId;
        results.className = 'sale-product-results';
        results.setAttribute('role', 'listbox');
        results.hidden = true;
        field.append(search, results);
        select.hidden = true;
        select.required = false;
        if (select.value) search.value = select.selectedOptions[0].textContent.trim();
        search.setCustomValidity(select.value ? '' : 'Selecione um produto da lista.');

        const close = () => { results.hidden = true; search.setAttribute('aria-expanded', 'false'); };
        const show = () => {
            const query = search.value.trim().toLocaleLowerCase('pt');
            const used = new Set(rows().filter(other => other !== row).map(other => other.querySelector('[data-item-product]').value));
            const matches = [...select.options].filter(option => option.value && !used.has(option.value) && option.textContent.toLocaleLowerCase('pt').includes(query));
            results.replaceChildren();
            if (matches.length === 0) {
                const empty = document.createElement('span');
                empty.className = 'sale-product-empty';
                empty.textContent = 'Nenhum produto encontrado';
                results.append(empty);
            }
            matches.forEach(option => {
                const choice = document.createElement('button');
                choice.type = 'button';
                choice.setAttribute('role', 'option');
                choice.textContent = option.textContent.trim();
                choice.addEventListener('mousedown', event => event.preventDefault());
                choice.addEventListener('click', () => {
                    select.value = option.value;
                    search.value = option.textContent.trim();
                    search.setCustomValidity('');
                    close();
                    refresh();
                    row.querySelector('[data-item-quantity]').focus();
                });
                results.append(choice);
            });
            results.hidden = false;
            search.setAttribute('aria-expanded', 'true');
        };
        search.addEventListener('focus', show);
        search.addEventListener('pointerdown', () => { if (results.hidden && document.activeElement === search) show(); });
        search.addEventListener('input', () => { select.value = ''; search.setCustomValidity('Selecione um produto da lista.'); show(); refresh(); });
        search.addEventListener('keydown', event => {
            if (event.key === 'Escape') { close(); return; }
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                if (results.hidden) show();
                const choices = [...results.querySelectorAll('button')];
                if (!choices.length) return;
                const current = choices.findIndex(choice => choice.classList.contains('active'));
                choices.forEach(choice => choice.classList.remove('active'));
                choices[(current + (event.key === 'ArrowDown' ? 1 : choices.length - 1)) % choices.length].classList.add('active');
            }
            if (event.key === 'Enter' && !results.hidden) {
                const choice = results.querySelector('button.active') || results.querySelector('button');
                if (choice) { event.preventDefault(); choice.click(); }
            }
        });
        field.addEventListener('focusout', () => { setTimeout(() => { if (!field.contains(document.activeElement)) close(); }, 0); });
        document.addEventListener('click', event => { if (!field.contains(event.target)) close(); });
        return { search, show };
    };
    const refresh = () => {
        let amountCents = 0;
        const discountCents = form.querySelector('[name="form_type"]').value === 'wholesale'
            ? Math.round(Number(customerSelect.selectedOptions[0]?.dataset.discount || 0) * 100) : 0;
        const eligibleProducts = customerSelect.selectedOptions[0]?.dataset.discountProducts || 'all';
        let discountedItems = 0;
        let discountExceedsPrice = false;
        rows().forEach((row, index) => {
            row.querySelector('[data-item-product]').name = `items[${index}][product_id]`;
            row.querySelector('[data-item-quantity]').name = `items[${index}][quantity]`;
            const saleMode = row.querySelector('[data-item-sale-mode]');
            if (saleMode) saleMode.name = `items[${index}][sale_mode]`;
            row.querySelector('[data-remove-item]').disabled = rows().length === 1;
            const selectedProduct = row.querySelector('[data-item-product]').selectedOptions[0];
            const withoutExchange = saleMode?.value === 'no_exchange';
            const priceCents = Math.round(Number(withoutExchange ? selectedProduct?.dataset.noExchangePrice || 0 : selectedProduct?.dataset.price || 0) * 100);
            if (saleMode) saleMode.setCustomValidity(withoutExchange && selectedProduct?.value && priceCents <= 0 ? 'Este produto ainda não tem preço para a venda de botija com gás.' : '');
            const quantity = Number(row.querySelector('[data-item-quantity]').value || 0);
            const itemDiscount = eligibleProducts === 'all' || eligibleProducts.split(',').includes(selectedProduct?.value) ? discountCents : 0;
            if (itemDiscount > 0 && selectedProduct?.value) discountedItems += quantity;
            if (priceCents > 0 && itemDiscount > priceCents) discountExceedsPrice = true;
            amountCents += Math.max(0, priceCents - itemDiscount) * quantity;
        });
        customerSelect.setCustomValidity(discountExceedsPrice ? 'O desconto do cliente excede o preço de revendedor de um dos produtos.' : '');
        if (discountNote) discountNote.textContent = discountExceedsPrice
            ? 'O desconto deste cliente excede o preço de um dos produtos selecionados.'
            : discountedItems > 0 ? `Desconto de ${new Intl.NumberFormat('pt-MZ', {minimumFractionDigits: 2, maximumFractionDigits: 2}).format(discountCents / 100)} MT em ${discountedItems} botija(s) elegível(eis), incluído no total.` : 'Sem desconto nos produtos selecionados.';
        add.disabled = rows().length >= Math.min(20, rows()[0].querySelector('[data-item-product]').options.length - 1);
        count.textContent = rows().length === 1 ? '1 produto nesta venda' : `${rows().length} produtos nesta venda`;
        total.textContent = new Intl.NumberFormat('pt-MZ', {minimumFractionDigits: 2, maximumFractionDigits: 2}).format(amountCents / 100) + ' MT';
    };
    add.addEventListener('click', () => {
        if (add.disabled) return;
        const row = rows()[0].cloneNode(true);
        row.querySelector('.sale-product-field input')?.remove();
        row.querySelector('.sale-product-results')?.remove();
        row.querySelector('[data-item-product]').value = '';
        if (row.querySelector('[data-item-sale-mode]')) row.querySelector('[data-item-sale-mode]').value = 'exchange';
        row.querySelector('[data-item-quantity]').value = '';
        list.appendChild(row);
        const productSearch = setupProductSearch(row);
        refresh();
        requestAnimationFrame(() => {
            productSearch.search.focus();
            productSearch.show();
        });
    });
    list.addEventListener('click', event => { if (event.target.closest('[data-remove-item]') && rows().length > 1) { event.target.closest('[data-sale-item]').remove(); refresh(); } });
    list.addEventListener('input', refresh);
    list.addEventListener('change', refresh);
    customerSelect.addEventListener('change', refresh);
    rows().forEach(setupProductSearch);
    refresh();
});

const saleConfirmDialog = document.querySelector('[data-sale-confirm-dialog]');
const saleConfirmButton = saleConfirmDialog.querySelector('[data-sale-confirm-submit]');
let pendingSaleForm = null;
let saleConfirmed = false;

document.querySelectorAll('form[data-sale-confirm]').forEach(form => {
    form.addEventListener('submit', event => {
        if (saleConfirmed && pendingSaleForm === form) {
            saleConfirmButton.disabled = true;
            return;
        }

        event.preventDefault();
        pendingSaleForm = form;
        const type = form.dataset.saleConfirm;
        const customer = form.querySelector('[name="customer_id"]');
        const destination = type === 'Venda a grosso'
            ? [form.querySelector('[name="location_id"]')?.selectedOptions[0]?.textContent.trim(), form.querySelector('[name="truck_plate"]').value.trim()].filter(Boolean).join(' → ')
            : form.querySelector('[name="location_id"]').selectedOptions[0]?.textContent.trim();

        saleConfirmDialog.querySelector('[data-sale-confirm-message]').textContent = `Confirma o registo desta ${type.toLowerCase()}?`;
        const saleDate = form.querySelector('[name="sale_date"]').value;
        saleConfirmDialog.querySelector('[data-sale-confirm-date]').textContent = saleDate ? saleDate.split('-').reverse().join('/') : '—';
        saleConfirmDialog.querySelector('[data-sale-confirm-customer]').textContent = customer.selectedOptions[0]?.textContent.trim() || 'Cliente genérico';
        const discount = Number(customer.selectedOptions[0]?.dataset.discount || 0);
        const eligible = customer.selectedOptions[0]?.dataset.discountProducts || 'all';
        const discounted = [...form.querySelectorAll('[data-item-product]')].some(input => input.value && (eligible === 'all' || eligible.split(',').includes(input.value)));
        saleConfirmDialog.querySelector('[data-sale-confirm-discount-row]').hidden = discount <= 0 || !discounted || type !== 'Venda a grosso';
        saleConfirmDialog.querySelector('[data-sale-confirm-discount]').textContent = new Intl.NumberFormat('pt-MZ', {minimumFractionDigits: 2, maximumFractionDigits: 2}).format(discount) + ' MT';
        saleConfirmDialog.querySelector('[data-sale-confirm-destination]').textContent = destination || '—';
        saleConfirmDialog.querySelector('[data-sale-confirm-total]').textContent = form.querySelector('[data-sale-total]').textContent;
        saleConfirmDialog.showModal();
    });
});

saleConfirmDialog.querySelector('[data-sale-confirm-back]').addEventListener('click', () => saleConfirmDialog.close());
saleConfirmDialog.addEventListener('close', () => {
    if (!saleConfirmed) pendingSaleForm = null;
});
saleConfirmButton.addEventListener('click', () => {
    if (!pendingSaleForm || saleConfirmed) return;
    saleConfirmed = true;
    pendingSaleForm.requestSubmit();
});

const cancelSaleDialog = document.querySelector('[data-cancel-sale-dialog]');
const cancelSaleForm = cancelSaleDialog.querySelector('[data-cancel-sale-form]');
const cancelSaleReason = cancelSaleDialog.querySelector('[data-cancel-sale-reason]');
const cancelSaleId = cancelSaleDialog.querySelector('[data-cancel-sale-id]');
const openCancelSale = (button, preserveReason = false) => {
    cancelSaleForm.action = button.dataset.cancelUrl;
    cancelSaleId.value = button.dataset.cancelId;
    cancelSaleDialog.querySelector('[data-cancel-sale-description]').textContent =
        `Venda #${button.dataset.cancelNumber}: ${button.dataset.cancelQuantity} botijas serão devolvidas ao estoque. Indique o motivo para confirmar.`;
    if (!preserveReason) cancelSaleReason.value = '';
    cancelSaleReason.setCustomValidity('');
    cancelSaleDialog.showModal();
    cancelSaleReason.focus();
};
document.querySelectorAll('[data-cancel-sale]').forEach(button => {
    button.addEventListener('click', () => openCancelSale(button));
});
cancelSaleDialog.querySelector('[data-cancel-sale-close]').addEventListener('click', () => cancelSaleDialog.close());
cancelSaleReason.addEventListener('input', () => cancelSaleReason.setCustomValidity(''));
cancelSaleForm.addEventListener('submit', event => {
    cancelSaleReason.value = cancelSaleReason.value.trim();
    if (!cancelSaleReason.value) {
        event.preventDefault();
        cancelSaleReason.setCustomValidity('Indique o motivo do cancelamento.');
        cancelSaleReason.reportValidity();
    }
});
@if($errors->has('cancellation_reason') && old('cancel_sale_id'))
const failedCancelButton = [...document.querySelectorAll('[data-cancel-sale]')]
    .find(button => button.dataset.cancelId === @json((string) old('cancel_sale_id')));
if (failedCancelButton) openCancelSale(failedCancelButton, true);
@endif

const damagedReturnDialog = document.querySelector('[data-damaged-return-dialog]');
const damagedReturnForm = damagedReturnDialog.querySelector('[data-damaged-return-form]');
document.querySelectorAll('[data-damaged-return]').forEach(button => button.addEventListener('click', () => {
    damagedReturnForm.action = button.dataset.returnUrl;
    damagedReturnDialog.querySelector('[data-damaged-return-description]').textContent = `Produto: ${button.dataset.returnProduct}. Pode devolver até ${button.dataset.returnMax} botijas desta venda.`;
    const quantity = damagedReturnDialog.querySelector('[data-damaged-return-quantity]');
    quantity.max = button.dataset.returnMax;
    quantity.value = 1;
    damagedReturnDialog.querySelector('[data-damaged-return-reason]').value = '';
    damagedReturnDialog.showModal();
    quantity.focus();
}));
damagedReturnDialog.querySelector('[data-damaged-return-close]').addEventListener('click', () => damagedReturnDialog.close());
</script>
@endpush
