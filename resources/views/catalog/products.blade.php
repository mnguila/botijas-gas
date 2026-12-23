@extends('layouts.app')
@section('title', 'Produtos')
@section('content')
<div class="operations-heading"><div><span class="section-eyebrow">Catálogo</span><h2 class="page-title">Produtos</h2></div>
    <div class="product-page-actions"><a class="small-link product-create-link" href="{{ route('products.create') }}">Adicionar produto</a>@if(auth()->user()->hasPermission('documents.print'))<a class="small-link stock-report-link" href="{{ route('products.stock.report') }}">Imprimir relatório de estoque</a>@endif</div>
</div>
<p class="page-subtitle">Consulte os saldos de botijas com gás e vazias. “Fora do armazém” inclui bancas, botijas em trânsito e vazias no fornecedor. As avarias são acompanhadas no menu Botijas avariadas.</p>
<div class="daily-closure-summary product-warehouse-summary" aria-label="Botijas físicas no armazém central">
    <article><span>Botijas no armazém central</span><strong>{{ number_format($warehouseFull + $warehouseEmpty, 0, ',', '.') }}</strong><small>Cheias e vazias, incluindo avariadas</small></article>
    <article><span>Com gás no armazém</span><strong>{{ number_format($warehouseFull, 0, ',', '.') }}</strong><small>Inclui as avariadas</small></article>
    <article><span>Vazias no armazém</span><strong>{{ number_format($warehouseEmpty, 0, ',', '.') }}</strong><small>Botijas físicas</small></article>
    <article class="product-warehouse-damaged"><span>Botijas avariadas</span><strong>{{ number_format($warehouseDamaged, 0, ',', '.') }}</strong><small>Separadas das disponíveis para venda</small></article>
</div>

<section class="panel">
    <h2>Produtos registados</h2>
    <label class="product-list-search" for="product-list-search">Procurar produto
        <input id="product-list-search" type="search" placeholder="Escreva a marca ou o peso da botija" autocomplete="off" aria-controls="registered-products-table">
    </label>
    <div class="tablewrap"><table id="registered-products-table">
        <thead><tr><th>Produto</th><th class="num">Cheias disponíveis</th><th class="num">Vazias no armazém</th><th class="num">Total no armazém</th><th class="num">Fora do armazém</th><th class="num">Total da empresa</th><th>Estoque</th><th>Ações</th></tr></thead>
        <tbody>@forelse($products as $product)
            @php($fullCentral = max(0, (int) $centralAvailable[$product->id]))
            @php($fullCentralPhysical = (int) $centralPhysical[$product->id])
            @php($emptyCentral = (int) $centralEmpty[$product->id])
            @php($outside = $outsideBalances[$product->id])
            @php($outsideTotal = $outside['full'] + $outside['empty'])
            <tr data-product-row data-product-name="{{ $product->label }}">
                <td><strong>{{ $product->label }}</strong>
                    @unless($product->isReadyForSale())<br><small class="muted">Pendente de preços para venda</small>@endunless
                </td>
                <td class="num"><strong>{{ number_format($fullCentral, 0, ',', '.') }}</strong>
                    <small class="sale-date">{{ number_format($product->damaged_quantity, 0, ',', '.') }} {{ $product->damaged_quantity === 1 ? 'avariada' : 'avariadas' }} à parte</small>
                </td>
                <td class="num"><strong>{{ number_format($emptyCentral, 0, ',', '.') }}</strong><small class="sale-date">{{ number_format($product->empty_quantity, 0, ',', '.') }} no total da empresa</small></td>
                <td class="num"><strong>{{ number_format($fullCentralPhysical + $emptyCentral, 0, ',', '.') }}</strong><small class="sale-date">Inclui avariadas</small></td>
                <td class="num"><strong>{{ number_format($outsideTotal, 0, ',', '.') }}</strong><small class="sale-date">{{ number_format($outside['full'], 0, ',', '.') }} com gás · {{ number_format($outside['empty'], 0, ',', '.') }} vazias</small></td>
                <td class="num"><strong>{{ number_format($product->quantity + $product->empty_quantity, 0, ',', '.') }}</strong><small class="sale-date">Dentro + fora</small></td>

                <td><div class="table-actions product-stock-actions">
                    <button class="smallbtn" type="button" data-stock-open data-stock-id="{{ $product->id }}" data-stock-label="{{ $product->label }}" data-stock-action="{{ route('products.stock.add', $product) }}">Adicionar estoque</button>
                    <button class="smallbtn secondary" type="button" data-correction-open data-correction-id="{{ $product->id }}" data-correction-label="{{ $product->label }}" data-correction-action="{{ route('products.stock.correct', $product) }}" data-correction-full="{{ max(0, $centralAvailable[$product->id]) }}" data-correction-empty="{{ max(0, $centralEmpty[$product->id]) }}">Corrigir excesso</button>
                </div></td>
                <td><div class="table-actions product-actions">
                    <a class="small-link" href="{{ route('products.history', $product) }}">Histórico</a>
                    <a class="small-link" href="{{ route('products.edit', $product) }}">Editar</a>
                    @if($product->stock_entries_exists || $product->quantity > 0 || $product->empty_quantity > 0)
                        <span class="muted" title="Só é possível apagar produtos sem estoque e sem histórico de movimentos">Não pode apagar</span>
                    @else
                        <form method="post" action="{{ route('products.destroy', $product) }}" onsubmit="return confirm('Apagar {{ $product->label }}? O produto ficará guardado no histórico.');">@csrf @method('DELETE')<button class="smallbtn danger" type="submit">Apagar</button></form>
                    @endif
                </div></td>
            </tr>
        @empty<tr><td colspan="8" class="muted">Ainda não há produtos.</td></tr>@endforelse
            @if($products->isNotEmpty())<tr id="product-search-empty" hidden><td colspan="8" class="muted">Nenhum produto corresponde à pesquisa.</td></tr>@endif
        </tbody>
    </table></div>
</section>

<dialog class="sale-confirm-dialog stock-dialog" id="stock-add-dialog" aria-labelledby="stock-add-title">
    <form method="post" class="sale-confirm-dialog-content" id="stock-add-form">@csrf
        <input type="hidden" name="stock_product_id" id="stock-product-id">
        <span class="section-eyebrow">Entrada no armazém central</span>
        <h2 id="stock-add-title">Adicionar estoque</h2>
        <p class="muted" id="stock-add-product"></p>
        @if($errors->any() && old('stock_product_id'))
            <div class="stock-dialog-errors" role="alert">{{ $errors->first() }}</div>
        @endif
        <div class="fields stock-dialog-fields">
            <label>Tipo de botija<select name="stock_kind" id="stock-kind" required>
                <option value="">Selecione o tipo</option>
                <option value="full">Com gás</option>
                <option value="empty">Vazia</option>
            </select></label>
            <label>Quantidade a adicionar<input type="number" name="quantity_added" min="1" max="1000000000" id="stock-quantity" required></label>
            <label>Observação <span class="muted">(opcional)</span><input name="note" maxlength="255" id="stock-note" placeholder="Ex.: Entrada recebida no armazém"></label>
        </div>
        <p class="muted stock-dialog-help">A quantidade será somada ao saldo atual do tipo selecionado.</p>
        <div class="sale-confirm-actions"><button type="button" class="sale-confirm-back" data-stock-close>Cancelar</button><button type="submit" class="sale-confirm-submit">Adicionar ao estoque</button></div>
    </form>
</dialog>

<dialog class="sale-confirm-dialog stock-dialog" id="stock-correction-dialog" aria-labelledby="stock-correction-title">
    <form method="post" class="sale-confirm-dialog-content" id="stock-correction-form">@csrf
        <input type="hidden" name="stock_correction_product_id" id="stock-correction-product-id">
        <span class="section-eyebrow">Ajuste auditável do armazém</span>
        <h2 id="stock-correction-title">Corrigir excesso de estoque</h2>
        <p class="muted" id="stock-correction-product"></p>
        @if($errors->any() && old('stock_correction_product_id'))
            <div class="stock-dialog-errors" role="alert">{{ $errors->first() }}</div>
        @endif
        <p class="muted">Use esta opção quando foram registadas mais botijas do que existem fisicamente. O lançamento original continuará no histórico.</p>
        <div class="fields stock-dialog-fields">
            <label>Tipo de botija<select name="stock_kind" id="correction-kind" required><option value="">Selecione o tipo</option><option value="full">Com gás</option><option value="empty">Vazia</option></select></label>
            <label>Quantidade a retirar<input type="number" name="quantity_removed" id="correction-quantity" min="1" max="1000000000" required></label>
            <label>Motivo da correção<input name="reason" id="correction-reason" minlength="5" maxlength="255" placeholder="Ex.: Saldo inicial lançado acima do inventário físico" required></label>
        </div>
        <p class="muted stock-dialog-help" id="correction-available"></p>
        <div class="sale-confirm-actions"><button type="button" class="sale-confirm-back" data-correction-close>Cancelar</button><button type="submit" class="sale-confirm-submit">Confirmar correção</button></div>
    </form>
</dialog>

<section class="panel">
    <h2>Histórico de movimentos de estoque</h2>
    <div class="tablewrap"><table>
        <thead><tr><th>Data</th><th>Produto</th><th class="num">Movimento</th><th class="num">Stock anterior</th><th class="num">Stock depois</th><th>Registado por</th><th>Observação</th></tr></thead>
        <tbody>@forelse($stockEntries as $entry)<tr>
            <td>{{ $entry->created_at->format('d/m/Y H:i') }}</td>
            <td>{{ $entry->product?->label ?? 'Produto removido #'.$entry->product_id }} · {{ $entry->stock_kind === 'empty' ? 'vazias' : 'com gás' }}@if($entry->product?->trashed()) <span class="pill">Arquivado</span>@endif</td>
            <td class="num">@if($entry->source === 'correction')<strong class="stock-correction-negative">−{{ number_format($entry->quantity_removed, 0, ',', '.') }}</strong><small class="sale-date">Correção</small>@else+{{ number_format($entry->quantity_added, 0, ',', '.') }}@endif</td>
            <td class="num">{{ number_format($entry->quantity_before, 0, ',', '.') }}</td>
            <td class="num">{{ number_format($entry->quantity_after, 0, ',', '.') }}</td>
            <td>{{ $entry->createdBy?->name ?? '—' }}</td>
            <td>{{ $entry->note ?? ($entry->source === 'initial' ? 'Estoque inicial' : '—') }}</td>
        </tr>@empty<tr><td colspan="7" class="muted">Ainda não há movimentos registados.</td></tr>@endforelse</tbody>
    </table></div>
    @if($stockEntries->hasPages())
        <nav class="history-pages" aria-label="Páginas do histórico">
            @if($stockEntries->previousPageUrl())<a href="{{ $stockEntries->previousPageUrl() }}">← Anterior</a>@endif
            <span>Página {{ $stockEntries->currentPage() }} de {{ $stockEntries->lastPage() }}</span>
            @if($stockEntries->nextPageUrl())<a href="{{ $stockEntries->nextPageUrl() }}">Próxima →</a>@endif
        </nav>
    @endif
</section>

<section class="panel">
    <h2>Histórico de produtos apagados</h2>
    <div class="tablewrap"><table>
        <thead><tr><th>Produto</th><th>Descrição</th><th class="num">Com gás</th><th class="num">Vazias</th><th class="num">Custo fornecedor</th><th class="num">Revendedor</th><th class="num">Unidade</th><th>Apagado em</th><th>Ação</th></tr></thead>
        <tbody>@forelse($archivedProducts as $product)<tr>
            <td><strong>{{ $product->label }}</strong></td>
            <td class="product-description">{{ $product->description ?: '—' }}</td>
            <td class="num">{{ number_format($product->quantity, 0, ',', '.') }}</td>
            <td class="num">{{ number_format($product->empty_quantity, 0, ',', '.') }}</td>
            <td class="num">{{ number_format($product->purchase_price, 2, ',', '.') }} MT</td>
            <td class="num">{{ number_format($product->reseller_price, 2, ',', '.') }} MT</td>
            <td class="num">{{ number_format($product->unit_price, 2, ',', '.') }} MT</td>
            <td>{{ $product->deleted_at->format('d/m/Y H:i') }}</td>
            <td><form method="post" action="{{ route('products.restore', $product->id) }}">@csrf @method('PATCH')<button class="smallbtn" type="submit">Restaurar</button></form></td>
        </tr>@empty<tr><td colspan="9" class="muted">Nenhum produto apagado.</td></tr>@endforelse</tbody>
    </table></div>
</section>
@endsection
@push('scripts')
<script>
(() => {
    const search = document.getElementById('product-list-search');
    const rows = [...document.querySelectorAll('#registered-products-table [data-product-row]')];
    const empty = document.getElementById('product-search-empty');
    const normalize = value => value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase('pt-MZ').trim();
    search.addEventListener('input', () => {
        const terms = normalize(search.value).split(/\s+/).filter(Boolean);
        let visible = 0;
        rows.forEach(row => {
            const name = normalize(row.dataset.productName);
            row.hidden = !terms.every(term => name.includes(term));
            if (!row.hidden) visible++;
        });
        if (empty) empty.hidden = visible !== 0;
    });
})();
(() => {
    const dialog = document.getElementById('stock-add-dialog');
    const form = document.getElementById('stock-add-form');
    const kind = document.getElementById('stock-kind');
    const quantity = document.getElementById('stock-quantity');
    const note = document.getElementById('stock-note');
    const productId = document.getElementById('stock-product-id');
    const productName = document.getElementById('stock-add-product');
    const open = (button, values = {}) => {
        form.reset();
        form.action = button.dataset.stockAction;
        productId.value = button.dataset.stockId;
        productName.textContent = button.dataset.stockLabel;
        kind.value = values.kind || '';
        quantity.value = values.quantity || '';
        note.value = values.note || '';
        dialog.showModal();
        kind.focus();
    };
    document.querySelectorAll('[data-stock-open]').forEach(button => {
        button.addEventListener('click', () => open(button));
    });
    dialog.querySelector('[data-stock-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', event => { if (event.target === dialog) dialog.close(); });
    @if($errors->any() && old('stock_product_id'))
        const previousButton = document.querySelector('[data-stock-id="{{ (int) old('stock_product_id') }}"]');
        if (previousButton) open(previousButton, {
            kind: @json(old('stock_kind')),
            quantity: @json(old('quantity_added')),
            note: @json(old('note')),
        });
    @endif
})();
(() => {
    const dialog = document.getElementById('stock-correction-dialog');
    const form = document.getElementById('stock-correction-form');
    const kind = document.getElementById('correction-kind');
    const quantity = document.getElementById('correction-quantity');
    const reason = document.getElementById('correction-reason');
    const available = document.getElementById('correction-available');
    let selectedButton = null;
    const updateAvailable = () => {
        const balance = Number(kind.value === 'full' ? selectedButton?.dataset.correctionFull : kind.value === 'empty' ? selectedButton?.dataset.correctionEmpty : 0);
        quantity.max = kind.value ? String(balance) : '1000000000';
        available.textContent = kind.value ? `${balance.toLocaleString('pt-MZ')} botijas deste tipo disponíveis para correção no armazém central.` : '';
    };
    const open = (button, values = {}) => {
        selectedButton = button;
        form.reset();
        form.action = button.dataset.correctionAction;
        document.getElementById('stock-correction-product-id').value = button.dataset.correctionId;
        document.getElementById('stock-correction-product').textContent = button.dataset.correctionLabel;
        kind.value = values.kind || '';
        quantity.value = values.quantity || '';
        reason.value = values.reason || '';
        updateAvailable();
        dialog.showModal();
        kind.focus();
    };
    document.querySelectorAll('[data-correction-open]').forEach(button => button.addEventListener('click', () => open(button)));
    kind.addEventListener('change', updateAvailable);
    dialog.querySelector('[data-correction-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', event => { if (event.target === dialog) dialog.close(); });
    form.addEventListener('submit', event => {
        if (!confirm(`Confirmar a retirada de ${quantity.value} botijas do estoque de ${selectedButton.dataset.correctionLabel}?`)) event.preventDefault();
    });
    @if($errors->any() && old('stock_correction_product_id'))
        const previousButton = document.querySelector('[data-correction-id="{{ (int) old('stock_correction_product_id') }}"]');
        if (previousButton) open(previousButton, {kind: @json(old('stock_kind')), quantity: @json(old('quantity_removed')), reason: @json(old('reason'))});
    @endif
})();
</script>
@endpush
