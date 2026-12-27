@extends('layouts.app')
@section('title', 'Alocar às bancas')
@section('content')
<div class="operations-heading">
    <div><span class="section-eyebrow">Distribuição</span><h2 class="page-title">Alocar botijas às bancas</h2><p class="page-subtitle">A alocação move botijas do estoque central para uma banca. O total de botijas permanece igual.</p></div>
    @if(auth()->user()->canRegisterSales())<a class="small-link" href="{{ route('sales.index') }}">Ver vendas →</a>@endif
</div>

<section class="panel">
    <h2>Registar distribuição</h2>
    @if($allocatableProducts->isEmpty() || $activeStands->isEmpty())
        <p class="muted">Cadastre uma banca e defina o custo e os dois preços de venda de pelo menos um produto antes de fazer uma alocação.</p>
    @else
        <p class="muted">Indique o transporte uma vez. Para cada banca, preencha apenas as quantidades dos tipos de botija que vai entregar.</p>
        <form method="post" action="{{ route('allocations.store') }}" data-allocation-trip>@csrf
            <div class="fields">
                <label>Data da distribuição<input type="date" name="allocation_date" max="{{ today()->toDateString() }}" value="{{ old('allocation_date', today()->toDateString()) }}" required></label>
                <label>Matrícula do camião<input name="truck_plate" maxlength="30" value="{{ old('truck_plate') }}" placeholder="Ex.: ABC-123-MP" required></label>
                <label>Nome do motorista<input name="driver_name" maxlength="100" value="{{ old('driver_name') }}" required></label>
            </div>
            <div class="allocation-trip-heading"><strong>Distribuição por banca</strong><small>Até 40 combinações de banca e produto por viagem</small></div>
            <div class="allocation-stand-list" data-allocation-stands>
                @foreach(old('stand_allocations', [['location_id' => '', 'quantities' => []]]) as $index => $standAllocation)
                    <section class="allocation-stand-card" data-allocation-stand>
                        <div class="allocation-stand-head">
                            <label>Banca ou posto
                                <select name="stand_allocations[{{ $index }}][location_id]" data-stand-select required>
                                    <option value="">Selecione a banca</option>
                                    @foreach($activeStands as $stand)@php($currentTotal = (int) ($standTotals[$stand->id] ?? 0))<option value="{{ $stand->id }}" @selected(($standAllocation['location_id'] ?? '') == $stand->id)>{{ $stand->name }} · {{ number_format($currentTotal, 0, ',', '.') }} {{ $currentTotal === 1 ? 'já alocada' : 'já alocadas' }}</option>@endforeach
                                </select>
                            </label>
                            <button type="button" class="allocation-trip-remove" data-allocation-remove aria-label="Remover banca">×</button>
                        </div>
                        <div class="allocation-stand-products">
                            @foreach($allocatableProducts as $product)
                                <label class="allocation-stand-product">
                                    <span><strong>{{ $product->label }}</strong><small>Central: {{ number_format($centralStock[$product->id] ?? 0, 0, ',', '.') }} · <span data-stand-current="{{ $product->id }}">Na banca: —</span></small></span>
                                    <input type="number" name="stand_allocations[{{ $index }}][quantities][{{ $product->id }}]" data-product-id="{{ $product->id }}" data-available="{{ $centralStock[$product->id] ?? 0 }}" min="0" max="1000000000" inputmode="numeric" placeholder="0" value="{{ $standAllocation['quantities'][$product->id] ?? '' }}" aria-label="Quantidade de {{ $product->label }}">
                                </label>
                            @endforeach
                        </div>
                        <p class="allocation-stand-total" data-stand-total>0 botijas para esta banca</p>
                    </section>
                @endforeach
            </div>
            <button type="button" class="allocation-trip-add" data-allocation-add>+ Adicionar outra banca</button>
            <p class="allocation-trip-summary" data-allocation-summary aria-live="polite"></p>
            <label class="allocation-trip-note">Observação <span class="muted">(opcional)</span><input name="note" maxlength="255" value="{{ old('note') }}" placeholder="Referência da viagem"></label>
            <button type="submit">Registar distribuição</button>
        </form>
    @endif
</section>

<section class="panel">
    <h2>Estoque por local</h2>
    @if($inTransitTotal > 0)<p class="muted">Existem {{ number_format($inTransitTotal, 0, ',', '.') }} botijas ainda marcadas em trânsito em registos antigos. Confirme a localização física antes de corrigir o inventário.</p>@endif
    <div class="tablewrap"><table>
        <thead><tr><th>Produto</th><th class="num">Estoque central</th>@if($inTransitTotal > 0)<th class="num">Em trânsito (histórico)</th>@endif @foreach($stands as $stand)<th class="num">{{ $stand->name }}@unless($stand->is_active) (inativo)@endunless</th>@endforeach<th class="num">Total disponível</th></tr></thead>
        <tbody>@forelse($products as $product)<tr>
            <td><strong>{{ $product->label }}</strong>
                @unless($product->isReadyForSale())
                    <br><small class="muted">Pendente de preços · não pode ser alocado</small>
                @endunless
            </td>
            <td class="num">{{ number_format($centralStock[$product->id] ?? 0, 0, ',', '.') }} disponíveis @if($centralDamaged[$product->id] > 0)<small class="sale-date">{{ number_format($centralDamaged[$product->id], 0, ',', '.') }} avariadas</small>@endif</td>
            @if($inTransitTotal > 0)<td class="num">{{ number_format($inTransitStock[$product->id] ?? 0, 0, ',', '.') }}</td>@endif
            @foreach($stands as $stand)@php($physical = (int) ($standStock->get($product->id)?->get($stand->id) ?? 0))@php($damaged = (int) ($standDamaged->get($product->id)?->get($stand->id) ?? 0))<td class="num">{{ number_format($physical - $damaged, 0, ',', '.') }} disponíveis @if($damaged > 0)<small class="sale-date">{{ number_format($damaged, 0, ',', '.') }} avariadas</small>@endif</td>@endforeach
            <td class="num"><strong>{{ number_format($product->quantity - $centralDamaged[$product->id] - ($standDamaged->get($product->id)?->sum() ?? 0), 0, ',', '.') }}</strong></td>
        </tr>@empty<tr><td colspan="{{ $stands->count() + ($inTransitTotal > 0 ? 4 : 3) }}" class="muted">Ainda não há produtos.</td></tr>@endforelse</tbody>
        <tfoot><tr class="allocation-totals">
            <th scope="row">Total por local</th>
            <th class="num">{{ number_format($centralTotal, 0, ',', '.') }}</th>
            @if($inTransitTotal > 0)<th class="num">{{ number_format($inTransitTotal, 0, ',', '.') }}</th>@endif
            @foreach($stands as $stand)
                <th class="num">{{ number_format($standTotals[$stand->id] ?? 0, 0, ',', '.') }}</th>
            @endforeach
            <th class="num">{{ number_format($overallTotal, 0, ',', '.') }}</th>
        </tr></tfoot>
    </table></div>
</section>

<section class="panel">
    <h2>Alocações recentes</h2>
    @forelse($allocationStands as $allocationStand)
    @php($standAllocations = $allocationsByStand->get($allocationStand->id, collect()))
    @php($activeAllocations = $standAllocations->whereNull('cancelled_at'))
    <section class="allocation-history-stand">
        <div class="allocation-history-stand-heading">
            <div><h3>{{ $allocationStand->name }}</h3><small>{{ $activeAllocations->count() }} {{ $activeAllocations->count() === 1 ? 'alocação ativa' : 'alocações ativas' }} · {{ number_format($activeAllocations->sum('quantity'), 0, ',', '.') }} botijas</small></div>
            @if(auth()->user()->is_super_admin && $activeAllocations->isNotEmpty())
                <button type="button" class="allocation-cancel-all-button" data-allocation-cancel-open data-allocation-id="stand-{{ $allocationStand->id }}" data-url="{{ route('allocations.stands.cancel', $allocationStand) }}" data-description="Todas as {{ $activeAllocations->count() }} alocações ativas de {{ $allocationStand->name }} ({{ number_format($activeAllocations->sum('quantity'), 0, ',', '.') }} botijas)">Cancelar todas da banca</button>
            @endif
        </div>
    <div class="tablewrap"><table>
        <thead><tr><th>Distribuição</th><th>Viagem / camião</th><th>Produto</th><th class="num">Quantidade</th><th>Registado por</th><th>Observação</th><th>Correções</th></tr></thead>
        <tbody>@foreach($standAllocations as $allocation)<tr>
            <td>{{ ($allocation->allocation_date ?? $allocation->created_at)->format('d/m/Y') }}<small class="sale-date">Registado em {{ $allocation->created_at->format('d/m/Y H:i') }}</small></td>
            <td>@if($allocation->dispatch)<strong>Viagem #{{ $allocation->dispatch->id }} · {{ $allocation->dispatch->truck_plate }}</strong><small class="sale-date">{{ $allocation->dispatch->driver_name }}</small>@else<span class="muted">Registo anterior</span>@endif</td>
            <td>{{ $allocation->product->label }} @if($allocation->cancelled_at)<small class="allocation-cancelled-label">Cancelada</small>@endif</td>
            <td class="num">{{ number_format($allocation->quantity, 0, ',', '.') }}</td>
            <td>{{ $allocation->createdBy?->name ?? '—' }}</td>
            <td>{{ $allocation->note ?? '—' }}</td>
            <td class="allocation-actions">
                @if($allocation->cancelled_at)
                    <span class="muted">{{ $allocation->cancelledBy?->name ?? 'Utilizador' }} · {{ $allocation->cancelled_at->format('d/m/Y H:i') }}</span>
                    <small class="sale-date">Motivo: {{ $allocation->cancellation_reason }}</small>
                @elseif(auth()->user()->is_super_admin)
                    <div class="allocation-action-buttons">
                        <button type="button" data-allocation-edit-open data-allocation-id="{{ $allocation->id }}" data-url="{{ route('allocations.update', $allocation) }}" data-product-id="{{ $allocation->product_id }}" data-location-id="{{ $allocation->location_id }}" data-quantity="{{ $allocation->quantity }}">Editar</button>
                        <button type="button" class="allocation-cancel-button" data-allocation-cancel-open data-allocation-id="{{ $allocation->id }}" data-url="{{ route('allocations.cancel', $allocation) }}" data-description="{{ $allocation->quantity }} × {{ $allocation->product->label }} · {{ $allocation->location->name }}">Cancelar</button>
                    </div>
                @else<span class="muted">—</span>@endif
                @if($allocation->revisions->isNotEmpty())
                    <details class="allocation-history-action"><summary>{{ $allocation->revisions->count() }} {{ $allocation->revisions->count() === 1 ? 'alteração' : 'alterações' }}</summary>
                        @foreach($allocation->revisions as $revision)
                            <p><strong>{{ $revision->created_at->format('d/m/Y H:i') }}</strong> · {{ $revision->changedBy?->name ?? 'Utilizador' }}<br>
                                {{ $revision->oldProduct?->label }} / {{ $revision->oldLocation?->name }} / {{ $revision->old_quantity }} → {{ $revision->newProduct?->label }} / {{ $revision->newLocation?->name }} / {{ $revision->new_quantity }}<br>
                                Motivo: {{ $revision->reason }}</p>
                        @endforeach
                    </details>
                @endif
            </td>
        </tr>@endforeach</tbody>
    </table></div>
    </section>
    @empty<p class="muted">Ainda não há alocações.</p>@endforelse
    @if($allocationStands->hasPages())<nav class="history-pages" aria-label="Páginas das bancas">@if($allocationStands->previousPageUrl())<a href="{{ $allocationStands->previousPageUrl() }}">← Anterior</a>@endif<span>Página {{ $allocationStands->currentPage() }} de {{ $allocationStands->lastPage() }}</span>@if($allocationStands->nextPageUrl())<a href="{{ $allocationStands->nextPageUrl() }}">Próxima →</a>@endif</nav>@endif
</section>
@if(auth()->user()->is_super_admin)
<dialog class="damage-dialog allocation-dialog" id="allocation-edit-dialog" aria-labelledby="allocation-edit-title">
    <form method="post" id="allocation-edit-form">@csrf @method('PATCH')
        <input type="hidden" name="_allocation_action" value="edit"><input type="hidden" name="_allocation_id">
        <h2 id="allocation-edit-title">Editar alocação</h2>
        <p class="muted">Corrija o produto, a banca ou a quantidade. O motivo ficará no histórico.</p>
        @if($errors->any() && old('_allocation_action') === 'edit')<div class="stock-dialog-errors" role="alert">{{ $errors->first() }}</div>@endif
        <div class="allocation-dialog-fields">
            <label>Produto<select name="product_id" required>@foreach($allocatableProducts as $product)<option value="{{ $product->id }}">{{ $product->label }}</option>@endforeach</select></label>
            <label>Banca<select name="location_id" required>@foreach($activeStands as $stand)<option value="{{ $stand->id }}">{{ $stand->name }}</option>@endforeach</select></label>
            <label>Quantidade<input type="number" name="quantity" min="1" max="1000000000" required></label>
            <label>Motivo da correção<textarea name="reason" rows="3" maxlength="500" required></textarea></label>
        </div>
        <div class="damage-dialog-actions"><button type="button" class="damage-dialog-dismiss" data-allocation-dialog-close>Voltar</button><button type="submit">Guardar correção</button></div>
    </form>
</dialog>
<dialog class="damage-dialog allocation-dialog" id="allocation-cancel-dialog" aria-labelledby="allocation-cancel-title">
    <form method="post" id="allocation-cancel-form">@csrf
        <input type="hidden" name="_allocation_action" value="cancel"><input type="hidden" name="_allocation_id">
        <h2 id="allocation-cancel-title">Cancelar alocação</h2>
        <p class="muted">As botijas voltarão ao estoque central se ainda estiverem disponíveis na banca. O cancelamento de todas as alocações é feito em conjunto; se alguma já depender de uma venda ou fecho, nenhuma será cancelada.</p>
        @if($errors->any() && old('_allocation_action') === 'cancel')<div class="stock-dialog-errors" role="alert">{{ $errors->first() }}</div>@endif
        <p class="allocation-dialog-description" data-allocation-cancel-description></p>
        <label class="allocation-cancel-reason">Motivo do cancelamento<textarea name="cancellation_reason" rows="3" maxlength="500" required></textarea></label>
        <div class="damage-dialog-actions"><button type="button" class="damage-dialog-dismiss" data-allocation-dialog-close>Voltar</button><button type="submit" class="allocation-confirm-cancel">Confirmar cancelamento</button></div>
    </form>
</dialog>
@endif
@endsection
@push('scripts')
<script>
const allocationTrip = document.querySelector('[data-allocation-trip]');
if (allocationTrip) {
    const currentByStand = @json($standCurrent);
    const list = allocationTrip.querySelector('[data-allocation-stands]');
    const add = allocationTrip.querySelector('[data-allocation-add]');
    const summary = allocationTrip.querySelector('[data-allocation-summary]');
    const rows = () => [...list.querySelectorAll('[data-allocation-stand]')];
    const refresh = () => {
        const selectedStands = rows().map(row => row.querySelector('[data-stand-select]').value).filter(Boolean);
        const productTotals = new Map();
        let total = 0;
        let combinations = 0;
        rows().forEach((row, index) => {
            const stand = row.querySelector('[data-stand-select]');
            stand.name = `stand_allocations[${index}][location_id]`;
            [...stand.options].forEach(option => option.disabled = option.value !== '' && option.value !== stand.value && selectedStands.includes(option.value));
            row.querySelectorAll('[data-stand-current]').forEach(label => {
                const current = stand.value ? Number(currentByStand[stand.value]?.[label.dataset.standCurrent] || 0) : null;
                label.textContent = current === null ? 'Na banca: —' : `Na banca: ${current.toLocaleString('pt-MZ')}`;
            });
            let standTotal = 0;
            row.querySelectorAll('[data-product-id]').forEach(input => {
                input.name = `stand_allocations[${index}][quantities][${input.dataset.productId}]`;
                const quantity = Math.max(0, Number(input.value) || 0);
                if (quantity > 0) {
                    combinations++;
                    standTotal += quantity;
                    productTotals.set(input.dataset.productId, (productTotals.get(input.dataset.productId) || 0) + quantity);
                }
            });
            total += standTotal;
            row.querySelector('[data-stand-total]').textContent = `${standTotal.toLocaleString('pt-MZ')} botijas para esta banca`;
            row.querySelector('[data-allocation-remove]').disabled = rows().length === 1;
        });
        add.disabled = rows().length >= {{ $activeStands->count() }} || rows().length >= 40;
        const exceeded = [...list.querySelectorAll('[data-product-id]')].some(input => (productTotals.get(input.dataset.productId) || 0) > Number(input.dataset.available));
        summary.textContent = `${total.toLocaleString('pt-MZ')} botijas · ${combinations} combinações de banca e produto${exceeded ? ' · Há quantidades superiores ao estoque central disponível.' : ''}`;
        summary.classList.toggle('is-error', exceeded || combinations > 40);
    };
    add.addEventListener('click', () => {
        if (add.disabled) return;
        const row = rows()[0].cloneNode(true);
        row.querySelector('[data-stand-select]').value = '';
        row.querySelectorAll('[data-product-id]').forEach(input => input.value = '');
        list.append(row);
        refresh();
        row.querySelector('[data-stand-select]').focus();
    });
    list.addEventListener('click', event => {
        if (event.target.closest('[data-allocation-remove]') && rows().length > 1) {
            event.target.closest('[data-allocation-stand]').remove();
            refresh();
        }
    });
    list.addEventListener('input', refresh);
    list.addEventListener('change', refresh);
    refresh();
}
const allocationEditDialog = document.getElementById('allocation-edit-dialog');
const allocationCancelDialog = document.getElementById('allocation-cancel-dialog');
if (allocationEditDialog && allocationCancelDialog) {
    const editForm = document.getElementById('allocation-edit-form');
    const cancelForm = document.getElementById('allocation-cancel-form');
    const openEdit = button => {
        editForm.action = button.dataset.url;
        editForm.elements['_allocation_id'].value = button.dataset.allocationId;
        editForm.elements['product_id'].value = button.dataset.productId;
        editForm.elements['location_id'].value = button.dataset.locationId;
        editForm.elements['quantity'].value = button.dataset.quantity;
        editForm.elements['reason'].value = '';
        allocationEditDialog.showModal();
        editForm.elements['product_id'].focus();
    };
    const openCancel = button => {
        cancelForm.action = button.dataset.url;
        cancelForm.elements['_allocation_id'].value = button.dataset.allocationId;
        cancelForm.querySelector('[data-allocation-cancel-description]').textContent = button.dataset.description;
        cancelForm.elements['cancellation_reason'].value = '';
        allocationCancelDialog.showModal();
        cancelForm.elements['cancellation_reason'].focus();
    };
    document.querySelectorAll('[data-allocation-edit-open]').forEach(button => button.addEventListener('click', () => openEdit(button)));
    document.querySelectorAll('[data-allocation-cancel-open]').forEach(button => button.addEventListener('click', () => openCancel(button)));
    document.querySelectorAll('[data-allocation-dialog-close]').forEach(button => button.addEventListener('click', () => button.closest('dialog').close()));
    [allocationEditDialog, allocationCancelDialog].forEach(dialog => dialog.addEventListener('click', event => {
        if (event.target === dialog) dialog.close();
    }));
    const previousAction = @json(old('_allocation_action'));
    const previousId = @json(old('_allocation_id'));
    if (previousAction === 'edit') {
        const button = [...document.querySelectorAll('[data-allocation-edit-open]')].find(item => item.dataset.allocationId === String(previousId));
        if (button) {
            openEdit(button);
            editForm.elements['product_id'].value = @json(old('product_id'));
            editForm.elements['location_id'].value = @json(old('location_id'));
            editForm.elements['quantity'].value = @json(old('quantity'));
            editForm.elements['reason'].value = @json(old('reason'));
        }
    } else if (previousAction === 'cancel') {
        const button = [...document.querySelectorAll('[data-allocation-cancel-open]')].find(item => item.dataset.allocationId === String(previousId));
        if (button) {
            openCancel(button);
            cancelForm.elements['cancellation_reason'].value = @json(old('cancellation_reason'));
        }
    }
}
</script>
@endpush
