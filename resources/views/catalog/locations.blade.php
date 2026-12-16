@extends('layouts.app')
@section('title', 'Locais de venda')
@section('content')
<span class="section-eyebrow">Pontos de venda</span>
<h2 class="page-title">Locais de venda</h2>
<p class="page-subtitle">Registe, renomeie e ative ou desative bancas, lojas e outros pontos físicos.</p>

<section class="panel">
    <h2>Adicionar local de venda</h2>
    <form method="post" action="{{ route('locations.store') }}">@csrf
        <label>Nome do local físico<input name="name" maxlength="100" value="{{ old('name') }}" placeholder="Ex.: Banca 1 ou Loja Sede" required></label>
        <button type="submit">Adicionar local</button>
    </form>
</section>

<section class="panel">
    <h2>Locais registados</h2>
    <p class="muted">Um local só pode ser desativado depois de regularizar todas as botijas com gás, vazias, avariadas e dívidas. O histórico permanece disponível.</p>
    <div class="tablewrap"><table>
        <thead><tr><th>Nome do local físico</th><th>Estado</th><th>Alterar nome</th><th>Ação</th></tr></thead>
        <tbody>@forelse($locations as $location)@php($stock = $stockByLocation->get($location->id))<tr>
            <td><strong>{{ $location->name }}</strong></td>
            <td><span class="pill">{{ $location->is_active ? 'Ativo' : 'Inativo' }}</span></td>
            <td><form method="post" action="{{ route('locations.update', $location) }}" class="location-name-form">@csrf @method('PATCH')
                <label class="sr-only" for="location-name-{{ $location->id }}">Novo nome de {{ $location->name }}</label>
                <input id="location-name-{{ $location->id }}" name="name" value="{{ $location->name }}" maxlength="100" required>
                <button type="submit" class="smallbtn">Guardar</button>
            </form></td>
            <td><form method="post" action="{{ route('locations.status', $location) }}" data-location-status-form>@csrf @method('PATCH')
                <input type="hidden" name="_location_status_id" value="{{ $location->id }}">
                <button type="submit" class="smallbtn {{ $location->is_active ? 'danger' : '' }}" @if($location->is_active) data-location-deactivate data-location-name="{{ $location->name }}" data-full="{{ (int) ($stock?->full_total ?? 0) }}" data-empty="{{ (int) ($stock?->empty_total ?? 0) }}" data-damaged="{{ (int) ($stock?->damaged_total ?? 0) }}" data-debt="{{ (int) ($stock?->debt_total ?? 0) }}" @endif>{{ $location->is_active ? 'Desativar' : 'Ativar' }}</button>
            </form></td>
        </tr>@empty<tr><td colspan="4" class="muted">Ainda não há locais de venda.</td></tr>@endforelse</tbody>
    </table></div>
</section>
<dialog class="damage-dialog" id="location-stock-dialog" aria-labelledby="location-stock-title">
    <h2 id="location-stock-title">Não é possível desativar</h2>
    <p class="muted" data-location-stock-message></p>
    <p class="location-stock-detail" data-location-stock-detail></p>
    @if($errors->has('location_status'))<div class="stock-dialog-errors" role="alert">{{ $errors->first('location_status') }}</div>@endif
    <div class="damage-dialog-actions"><button type="button" class="damage-dialog-dismiss" data-location-stock-close>Entendi</button></div>
</dialog>
<style>.location-name-form{display:flex;align-items:center;gap:8px}.location-name-form input{min-width:190px;max-width:320px}.location-stock-detail{padding:12px 14px;border:1px solid #e2ede9;border-radius:9px;background:#f7fbf9;color:#315750;font-size:12px;font-weight:800;line-height:1.6}</style>
@endsection
@push('scripts')
<script>
const locationStockDialog = document.getElementById('location-stock-dialog');
if (locationStockDialog) {
    const showPendingStock = button => {
        locationStockDialog.querySelector('[data-location-stock-message]').textContent = `O local ${button.dataset.locationName} tem botijas por regularizar. Faça o fecho ou a devolução ao armazém antes de desativar.`;
        locationStockDialog.querySelector('[data-location-stock-detail]').textContent = `${button.dataset.full} com gás · ${button.dataset.empty} vazias · ${button.dataset.damaged} avariadas · ${button.dataset.debt} em dívida`;
        locationStockDialog.showModal();
    };
    document.querySelectorAll('[data-location-deactivate]').forEach(button => {
        button.closest('form').addEventListener('submit', event => {
            if (['full', 'empty', 'damaged', 'debt'].some(field => Number(button.dataset[field]) > 0)) {
                event.preventDefault();
                showPendingStock(button);
            }
        });
    });
    locationStockDialog.querySelector('[data-location-stock-close]').addEventListener('click', () => locationStockDialog.close());
    locationStockDialog.addEventListener('click', event => { if (event.target === locationStockDialog) locationStockDialog.close(); });
    @if($errors->has('location_status'))
        const rejectedId = @json(old('_location_status_id'));
        const rejectedButton = [...document.querySelectorAll('[data-location-deactivate]')].find(button =>
            button.closest('form')?.querySelector('[name="_location_status_id"]')?.value === String(rejectedId));
        if (rejectedButton) showPendingStock(rejectedButton);
    @endif
}
</script>
@endpush
