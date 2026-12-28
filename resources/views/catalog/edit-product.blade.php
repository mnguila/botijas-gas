@extends('layouts.app')
@section('title', 'Editar produto')
@section('content')
<span class="section-eyebrow">Catálogo</span>
<h2 class="page-title">Editar produto</h2>
<p class="page-subtitle">{{ $product->label }}</p>
<section class="panel">
    <p class="muted">Quantidade atual: <strong>{{ number_format($product->quantity, 0, ',', '.') }}</strong> com gás e <strong>{{ number_format($product->empty_quantity, 0, ',', '.') }}</strong> vazias. Para aumentar os saldos, use “Adicionar estoque” na página Produtos.</p>
    <form method="post" action="{{ route('products.update', $product) }}">@csrf @method('PATCH')
        <div class="fields three">
            <label>Marca<input name="brand" maxlength="100" value="{{ old('brand', $product->brand) }}" required></label>
            <label>Peso (kg)<input type="number" name="weight_kg" min="1" max="999" value="{{ old('weight_kg', $product->weight_kg) }}" required></label>
            <label>Custo fornecedor (MT)<input type="number" name="purchase_price" step="0.01" min="0" value="{{ old('purchase_price', $product->purchase_price) }}" required></label>
            <label>Preço da venda de gás a grosso (MT) <span class="muted">(opcional)</span><input type="number" name="reseller_price" step="0.01" min="0" value="{{ old('reseller_price', (float) $product->reseller_price > 0 ? $product->reseller_price : '') }}"></label>
            <label>Preço da venda de gás por unidade (MT) <span class="muted">(opcional)</span><input type="number" name="unit_price" step="0.01" min="0" value="{{ old('unit_price', (float) $product->unit_price > 0 ? $product->unit_price : '') }}"></label>
            <label>Preço da venda de botija com gás (MT) <span class="muted">(opcional)</span><input type="number" name="unit_no_exchange_price" step="0.01" min="0" value="{{ old('unit_no_exchange_price', (float) $product->unit_no_exchange_price > 0 ? $product->unit_no_exchange_price : '') }}"></label>
            <label class="field-wide">Descrição do produto <span class="muted">(opcional)</span><textarea name="description" maxlength="1000" rows="3">{{ old('description', $product->description) }}</textarea></label>
        </div>
        <input type="hidden" name="allow_model_exchange" value="0">
        <label class="product-exchange-option"><input type="checkbox" name="allow_model_exchange" value="1" @checked(old('allow_model_exchange', $product->allow_model_exchange))><span><strong>Permitir troca por outro modelo do mesmo peso</strong><small>No fecho diário, esta botija poderá ser vendida recebendo uma vazia de outra marca com os mesmos kg.</small></span></label>
        <p class="muted">As botijas vazias são contabilizadas no mesmo produto, sem preço de venda.</p>
        <div class="form-actions"><button type="submit">Guardar alterações</button><a href="{{ route('products.index') }}">Cancelar</a></div>
    </form>
</section>
@endsection
