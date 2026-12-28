@extends('layouts.app')
@section('title', 'Adicionar produto')
@section('content')
<span class="section-eyebrow">Catálogo</span>
<h2 class="page-title">Adicionar produto</h2>
<p class="page-subtitle">Registe a marca, o peso e as quantidades iniciais de botijas com gás e vazias.</p>
<section class="panel">
    <form method="post" action="{{ route('products.store') }}">@csrf
        <div class="fields three">
            <label>Marca<input name="brand" maxlength="100" value="{{ old('brand') }}" required></label>
            <label>Peso (kg)<input type="number" name="weight_kg" min="1" max="999" value="{{ old('weight_kg') }}" required></label>
        </div>
        <h3>Botijas com gás</h3>
        <div class="fields three">
            <label>Quantidade inicial com gás<input type="number" name="full_quantity" min="0" max="1000000000" value="{{ old('full_quantity', 0) }}" required></label>
            <label>Custo fornecedor (MT)<input type="number" name="purchase_price" step="0.01" min="0" value="{{ old('purchase_price') }}" required></label>
            <label>Preço Revendedor (MT) <span class="muted">(opcional)</span><input type="number" name="reseller_price" step="0.01" min="0" value="{{ old('reseller_price') }}"></label>
            <label>Preço Unitário (MT) <span class="muted">(opcional)</span><input type="number" name="unit_price" step="0.01" min="0" value="{{ old('unit_price') }}"></label>
            <label>Preço da venda de botija com gás (MT) <span class="muted">(opcional)</span><input type="number" name="unit_no_exchange_price" step="0.01" min="0" value="{{ old('unit_no_exchange_price') }}"></label>
        </div>
        <h3>Botijas vazias</h3>
        <div class="fields three">
            <label>Quantidade inicial vazia no armazém<input type="number" name="empty_quantity" min="0" max="1000000000" value="{{ old('empty_quantity', 0) }}" required></label>
        </div>
        <input type="hidden" name="allow_model_exchange" value="0">
        <label class="product-exchange-option"><input type="checkbox" name="allow_model_exchange" value="1" @checked(old('allow_model_exchange', false))><span><strong>Permitir troca por outro modelo do mesmo peso</strong><small>No fecho diário, esta botija poderá ser vendida recebendo uma vazia de outra marca com os mesmos kg.</small></span></label>
        <div class="fields">
            <label class="field-wide">Descrição do produto <span class="muted">(opcional)</span><textarea name="description" maxlength="1000" rows="3" placeholder="Ex.: Botija de gás doméstico com 9 kg">{{ old('description') }}</textarea></label>
        </div>
        <p class="muted">As vazias servem apenas para controlo físico do armazém. Não têm preço nem podem ser vendidas ou enviadas às bancas.</p>
        <div class="form-actions"><button type="submit">Guardar produto</button><a href="{{ route('products.index') }}">Cancelar</a></div>
    </form>
</section>
@endsection
