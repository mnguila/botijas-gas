@extends('layouts.app')
@section('title', 'Botijas avariadas')
@section('content')
<div class="operations-heading">
    <div>
        <span class="section-eyebrow">Controle de estoque</span>
        <h2 class="page-title">Botijas avariadas</h2>
        <p class="page-subtitle">Registe as avarias do armazém central e acompanhe as botijas indisponíveis para venda.</p>
    </div>
</div>

<div class="damage-summary" aria-label="Resumo das botijas avariadas">
    <article>
        <span>Botijas avariadas</span>
        <strong>{{ number_format($centralDamaged, 0, ',', '.') }}</strong>
        <small>No armazém central · indisponíveis para venda</small>
    </article>
    <article>
        <span>Tipos de botija afetados</span>
        <strong>{{ number_format($damageBalances->count(), 0, ',', '.') }}</strong>
        <small>Produtos com avarias registadas</small>
    </article>
</div>
@if($unlinkedReplacementProducts->isNotEmpty())
    <div class="alert error" role="alert">Existem trocas antigas sem ocorrência identificada. A troca e o cancelamento desses produtos ficam suspensos até à reconciliação do histórico.</div>
@endif

<div class="damage-workspace">
    <section class="panel damage-register">
        <span class="section-eyebrow">Novo registo</span>
        <h2>Registar avaria</h2>
        <p class="muted">Selecione as botijas com problemas que já se encontram no armazém central.</p>
        <form method="post" action="{{ route('damages.store') }}">
            @csrf
            <div class="damage-fields">
                <div class="damage-product-field" data-damage-product-field>
                    <label for="damage-product-select" data-damage-product-label>Tipo de botija</label>
                    <select id="damage-product-select" name="product_id" required data-damage-product-select>
                        <option value="">Selecione o produto</option>
                        @foreach($products as $product)
                            <option value="{{ $product->id }}" @selected(old('product_id') == $product->id)>{{ $product->label }} · {{ number_format($centralAvailable[$product->id], 0, ',', '.') }} disponíveis no armazém</option>
                        @endforeach
                    </select>
                </div>
                <label>Quantidade avariada
                    <input type="number" name="quantity" min="1" max="1000000000" value="{{ old('quantity') }}" placeholder="Ex.: 2" required>
                </label>
                <label>Motivo da avaria
                    <textarea name="reason" maxlength="500" rows="3" placeholder="Descreva o problema encontrado" required>{{ old('reason') }}</textarea>
                </label>
            </div>
            <p class="damage-form-note">A quantidade será descontada do saldo disponível do armazém central.</p>
            <button type="submit" @disabled($products->isEmpty())>Registar avaria</button>
        </form>
        @if(auth()->user()->canRegisterSales())
            <p class="damage-return-note">Botija devolvida por um cliente? Registe a troca ou o reembolso na <a href="{{ route('sales.index') }}">venda correspondente</a>.</p>
        @endif
    </section>

    <section class="panel damage-balance">
        <div class="damage-panel-heading">
            <div>
                <span class="section-eyebrow">Saldo atual</span>
                <h2>Avariadas por produto</h2>
            </div>
            <span class="damage-count">{{ $damageBalances->count() }} {{ $damageBalances->count() === 1 ? 'produto' : 'produtos' }}</span>
        </div>
        @if($damageBalances->isEmpty())
            <div class="damage-empty">
                <strong>Sem botijas avariadas</strong>
                <p>Aqui aparecerá o saldo de cada produto depois do primeiro registo.</p>
            </div>
        @else
            <div class="tablewrap"><table class="damage-balance-table">
                <thead><tr><th>Produto</th><th class="num">Disponíveis</th><th class="num">Avariadas</th><th>Ação</th></tr></thead>
                <tbody>
                    @foreach($damageBalances as $product)
                        <tr>
                            <td><strong>{{ $product->label }}</strong></td>
                            <td class="num">{{ number_format($centralAvailable[$product->id], 0, ',', '.') }}</td>
                            <td class="num"><strong>{{ number_format($product->damaged_quantity, 0, ',', '.') }}</strong></td>
                            <td>
                                @if($unlinkedReplacementProducts->contains($product->id))
                                    <span class="muted">Aguardar reconciliação</span>
                                @elseif($replaceableOccurrences->contains('product_id', $product->id))
                                    <button type="button" class="damage-replace-button" data-damage-replace-open
                                        data-product-id="{{ $product->id }}"
                                        data-product="{{ $product->label }}"
                                        data-maximum="{{ $product->damaged_quantity }}">Registar troca</button>
                                @else
                                    <span class="muted">Sem ocorrência pendente</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table></div>
        @endif
    </section>
</div>

<section class="panel damage-history">
    <div class="damage-panel-heading">
        <div>
            <span class="section-eyebrow">Rastreabilidade</span>
            <h2>Histórico de ocorrências</h2>
        </div>
        <span class="damage-count">{{ number_format($events->total(), 0, ',', '.') }} registos</span>
    </div>
    <div class="tablewrap"><table>
        <thead><tr><th>Data</th><th>Produto</th><th>Ocorrência</th><th class="num">Botijas</th><th>Detalhes</th><th>Registado por</th><th>Ações</th></tr></thead>
        <tbody>
            @forelse($events as $event)
                <tr>
                    <td>{{ $event->created_at->format('d/m/Y H:i') }}</td>
                    <td><strong>{{ $event->product?->label ?? 'Produto removido' }}</strong></td>
                    <td>
                        <span class="damage-event-kind">{{ ['receipt' => 'Avaria na entrada', 'detected' => 'Avaria detetada', 'exchange' => 'Troca ao cliente', 'refund' => 'Reembolso', 'supplier_replacement' => 'Troca do fornecedor'][$event->kind] ?? $event->kind }}</span>
                        @if($event->cancelled_at)<small class="sale-date">Cancelado</small>@endif
                        @if($event->saleItem)<small class="sale-date">Venda #{{ str_pad((string) $event->saleItem->id, 6, '0', STR_PAD_LEFT) }}</small>@endif
                    </td>
                    @php($replaced = (int) ($event->replacements_sum_quantity ?? 0))
                    @php($pending = max(0, $event->quantity - $replaced))
                    @php($isDamageOccurrence = in_array($event->kind, ['detected', 'receipt', 'exchange', 'refund'], true))
                    @php($isUnlinked = $unlinkedReplacementProducts->contains($event->product_id))
                    <td class="num">{{ number_format($event->quantity, 0, ',', '.') }}
                        @if($isDamageOccurrence && !$event->cancelled_at)
                            <small class="damage-progress">{{ number_format($replaced, 0, ',', '.') }} trocadas · {{ number_format($pending, 0, ',', '.') }} pendentes</small>
                        @endif
                    </td>
                    <td class="damage-details">
                        <strong>{{ $event->supplier_name ?: $event->reason }}</strong>
                        @if($event->kind === 'supplier_replacement' && $event->supplier_name && $event->reason !== 'Troca de botijas avariadas pelo fornecedor')<small>Observação: {{ $event->reason }}</small>@endif
                        @if($event->location)<small>Origem: {{ $event->location->name }}</small>@endif
                        @if($event->kind === 'supplier_replacement')<small>Reposição: {{ $event->receivedLocation?->name ?? 'Armazém central' }}</small>@endif
                        @if($event->kind === 'supplier_replacement')<small>{{ $event->sourceDamage ? 'Ocorrência #'.$event->sourceDamage->id : 'Ocorrência anterior não associada' }}</small>@endif
                        @if($event->replacement_date)<small>Data da troca: {{ $event->replacement_date->format('d/m/Y') }}</small>@endif
                        @if($event->refund_cents)<small>Reembolso: {{ number_format($event->refund_cents / 100, 2, ',', '.') }} MT</small>@endif
                        @if($event->reference)<small>Ref.: {{ $event->reference }}</small>@endif
                        @if($event->cancelled_at)<small>Cancelado por {{ $event->cancelledBy?->name ?? '—' }}: {{ $event->cancellation_reason }}</small>@endif
                        @if($event->revisions->isNotEmpty())
                            <details class="damage-revisions"><summary>Ver {{ $event->revisions->count() }} {{ $event->revisions->count() === 1 ? 'correção' : 'correções' }}</summary>
                                @foreach($event->revisions as $revision)
                                    <p>{{ $revision->created_at->format('d/m/Y H:i') }} · {{ $revision->changedBy?->name ?? '—' }}<br>
                                        {{ $revision->oldProduct?->label ?? 'Produto removido' }} ({{ $revision->old_quantity }}) → {{ $revision->newProduct?->label ?? 'Produto removido' }} ({{ $revision->new_quantity }})<br>
                                        Motivo: {{ $revision->old_reason }} → {{ $revision->new_reason }}
                                    </p>
                                @endforeach
                            </details>
                        @endif
                    </td>
                    <td>{{ $event->createdBy?->name ?? '—' }}</td>
                    <td>
                        @if($event->kind === 'detected' && !$event->product_sale_id && !$event->cancelled_at && !$event->product?->trashed() && !$isUnlinked && $replaced === 0)
                            <div class="damage-actions">
                                <button type="button" class="smallbtn damage-cancel-button" data-damage-cancel-open
                                    data-url="{{ route('damages.cancel', $event) }}"
                                    data-product="{{ $event->product->label }}"
                                    data-quantity="{{ $event->quantity }}">Cancelar</button>
                            </div>
                        @elseif($isDamageOccurrence && !$event->cancelled_at && $pending === 0 && $replaced > 0)
                            <span class="muted">Troca concluída</span>
                        @elseif($isDamageOccurrence && !$event->cancelled_at && $isUnlinked)
                            <span class="muted">Aguardar reconciliação</span>
                        @else
                            <span class="muted">—</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="damage-history-empty">Ainda não há ocorrências registadas.</td></tr>
            @endforelse
        </tbody>
    </table></div>
    @if($events->hasPages()){{ $events->links() }}@endif
</section>

<dialog class="damage-dialog" id="damage-replacement-dialog" aria-labelledby="damage-replacement-title">
    <form method="post" data-damage-replacement-form>
        @csrf
        <input type="hidden" name="_replacement_form" value="1">
        <span class="section-eyebrow">Reposição no armazém central</span>
        <h2 id="damage-replacement-title">Registar troca do fornecedor</h2>
        <p class="muted" data-damage-replacement-description></p>
        @if($errors->any() && old('_replacement_form'))<p class="damage-replacement-error" role="alert">{{ $errors->first() }}</p>@endif
        <div class="damage-fields">
            <label>Ocorrência de avaria<select name="source_damage_event_id" data-damage-replacement-source required>
                <option value="">Selecione a ocorrência</option>
                @foreach($replaceableOccurrences as $occurrence)
                    <option value="{{ $occurrence->id }}" data-product-id="{{ $occurrence->product_id }}"
                        data-url="{{ route('damages.replace', $occurrence) }}"
                        data-pending="{{ $occurrence->quantity - (int) ($occurrence->replacements_sum_quantity ?? 0) }}">
                        #{{ $occurrence->id }} · {{ $occurrence->created_at->format('d/m/Y') }} · {{ $occurrence->reason }} · {{ $occurrence->quantity - (int) ($occurrence->replacements_sum_quantity ?? 0) }} pendentes
                    </option>
                @endforeach
            </select></label>
            <label>Quantidade recebida<input type="number" name="quantity" min="1" max="1000000000" required></label>
            <label>Data da troca<input type="date" name="replacement_date" max="{{ now()->toDateString() }}" required></label>
            <label>Fornecedor <span class="muted">(opcional)</span><input name="supplier_name" maxlength="150"></label>
            <label>Referência <span class="muted">(opcional)</span><input name="reference" maxlength="150"></label>
            <label>Observação <span class="muted">(opcional)</span><textarea name="note" maxlength="500" rows="3"></textarea></label>
        </div>
        <p class="damage-form-note">A quantidade sairá das avariadas e voltará a ficar disponível para venda. O total físico de botijas não muda.</p>
        <div class="damage-dialog-actions"><button type="button" class="damage-dialog-dismiss" data-damage-dialog-close>Voltar</button><button type="submit">Confirmar troca</button></div>
    </form>
</dialog>

<dialog class="damage-dialog" id="damage-cancel-dialog" aria-labelledby="damage-cancel-title">
    <form method="post" data-damage-cancel-form>
        @csrf
        <span class="section-eyebrow">Cancelar registo</span>
        <h2 id="damage-cancel-title">Cancelar avaria</h2>
        <p class="muted" data-damage-cancel-description></p>
        <label>Motivo do cancelamento<textarea name="cancellation_reason" maxlength="500" rows="3" placeholder="Explique por que o registo deve ser cancelado" required></textarea></label>
        <div class="damage-dialog-actions">
            <button type="button" class="damage-dialog-dismiss" data-damage-dialog-close>Voltar</button>
            <button type="submit" class="danger">Confirmar cancelamento</button>
        </div>
    </form>
</dialog>
@endsection
@push('scripts')
<script>
document.querySelectorAll('[data-damage-product-field]').forEach((damageProductField, index) => {
    const select = damageProductField.querySelector('[data-damage-product-select]');
    const label = damageProductField.querySelector('[data-damage-product-label]');
    const search = document.createElement('input');
    const results = document.createElement('div');
    const quantity = damageProductField.closest('form').querySelector('[name="quantity"]');
    search.id = `damage-product-search-${index}`;
    search.type = 'search';
    search.placeholder = 'Escreva o nome da botija';
    search.autocomplete = 'off';
    search.required = true;
    search.setAttribute('role', 'combobox');
    search.setAttribute('aria-autocomplete', 'list');
    search.setAttribute('aria-controls', `damage-product-options-${index}`);
    search.setAttribute('aria-expanded', 'false');
    results.id = `damage-product-options-${index}`;
    results.className = 'damage-product-results';
    results.setAttribute('role', 'listbox');
    results.hidden = true;
    damageProductField.append(search, results);
    label.htmlFor = search.id;
    select.hidden = true;
    select.required = false;
    damageProductField.syncProductSearch = () => {
        search.value = select.value ? select.selectedOptions[0].textContent.trim() : '';
        search.setCustomValidity(select.value ? '' : 'Selecione uma botija da lista.');
    };
    damageProductField.syncProductSearch();

    const closeResults = () => {
        results.hidden = true;
        search.setAttribute('aria-expanded', 'false');
    };
    const showResults = () => {
        const query = search.value.trim().toLocaleLowerCase('pt');
        const matches = [...select.options].filter(option => option.value && option.textContent.toLocaleLowerCase('pt').includes(query));
        results.replaceChildren();
        if (!matches.length) {
            const empty = document.createElement('span');
            empty.className = 'damage-product-empty';
            empty.textContent = 'Nenhuma botija encontrada';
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
                closeResults();
                quantity?.focus();
            });
            results.append(choice);
        });
        results.hidden = false;
        search.setAttribute('aria-expanded', 'true');
    };
    search.addEventListener('focus', showResults);
    search.addEventListener('input', () => {
        select.value = '';
        search.setCustomValidity('Selecione uma botija da lista.');
        showResults();
    });
    search.addEventListener('keydown', event => {
        if (event.key === 'Escape') { closeResults(); return; }
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            if (results.hidden) showResults();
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
    damageProductField.addEventListener('focusout', () => {
        setTimeout(() => { if (!damageProductField.contains(document.activeElement)) closeResults(); }, 0);
    });
    document.addEventListener('click', event => {
        if (!damageProductField.contains(event.target)) closeResults();
    });
});

const replacementDialog = document.getElementById('damage-replacement-dialog');
const replacementForm = replacementDialog.querySelector('[data-damage-replacement-form]');
const replacementSource = replacementDialog.querySelector('[data-damage-replacement-source]');
const replacementOptions = [...replacementSource.options].filter(option => option.value);
const replacementSubmit = replacementForm.querySelector('button[type="submit"]');
let replacementProduct = null;
const syncReplacementSource = (clearQuantity = false) => {
    const selected = replacementSource.selectedOptions[0];
    const limit = Math.min(Number(selected?.dataset.pending || 0), Number(replacementProduct?.dataset.maximum || 0));
    replacementForm.action = selected?.dataset.url || '#';
    replacementForm.elements.quantity.max = limit || 1;
    if (clearQuantity) replacementForm.elements.quantity.value = '';
    replacementSubmit.disabled = !selected?.value || limit < 1;
    replacementDialog.querySelector('[data-damage-replacement-description]').textContent = selected?.value
        ? `${replacementProduct.dataset.product} · até ${limit} botijas pendentes nesta ocorrência`
        : `${replacementProduct.dataset.product} · escolha a ocorrência a que pertence a troca`;
};
const openReplacement = (button, values = {}) => {
    replacementForm.reset();
    replacementProduct = button;
    replacementSource.replaceChildren(new Option('Selecione a ocorrência', ''));
    replacementOptions.filter(option => option.dataset.productId === button.dataset.productId)
        .forEach(option => replacementSource.add(option.cloneNode(true)));
    replacementSource.value = values.source || '';
    syncReplacementSource();
    replacementForm.elements.quantity.value = values.quantity || '';
    replacementForm.elements.replacement_date.value = values.date || @json(now()->toDateString());
    replacementForm.elements.supplier_name.value = values.supplier || '';
    replacementForm.elements.reference.value = values.reference || '';
    replacementForm.elements.note.value = values.note || '';
    replacementDialog.showModal();
    replacementSource.focus();
};
replacementSource.addEventListener('change', () => syncReplacementSource(true));
document.querySelectorAll('[data-damage-replace-open]').forEach(button => button.addEventListener('click', () => openReplacement(button)));
@if($errors->any() && old('_replacement_form'))
    const previousSource = replacementOptions.find(option => option.value === @json((string) old('source_damage_event_id')));
    const previousReplacement = previousSource && document.querySelector(`[data-damage-replace-open][data-product-id="${previousSource.dataset.productId}"]`);
    if (previousReplacement) openReplacement(previousReplacement, {
        source: @json((string) old('source_damage_event_id')),
        quantity: @json(old('quantity')),
        date: @json(old('replacement_date')),
        supplier: @json(old('supplier_name')),
        reference: @json(old('reference')),
        note: @json(old('note')),
    });
@endif
const cancelDialog = document.getElementById('damage-cancel-dialog');
document.querySelectorAll('[data-damage-cancel-open]').forEach(button => button.addEventListener('click', () => {
    const form = cancelDialog.querySelector('[data-damage-cancel-form]');
    form.action = button.dataset.url;
    form.elements.cancellation_reason.value = '';
    cancelDialog.querySelector('[data-damage-cancel-description]').textContent =
        `${button.dataset.quantity} botijas · ${button.dataset.product}. Ao cancelar, esta quantidade volta ao estoque disponível do armazém central.`;
    cancelDialog.showModal();
}));
document.querySelectorAll('[data-damage-dialog-close]').forEach(button => button.addEventListener('click', () => button.closest('dialog').close()));
</script>
@endpush
