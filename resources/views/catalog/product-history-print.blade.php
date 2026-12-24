<!doctype html>
<html lang="pt">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Histórico · {{ $product->label }}</title>
    <style>
        *{box-sizing:border-box}body{margin:0;background:#edf2f0;color:#20383c;font:12px/1.45 Arial,sans-serif}.print-actions{max-width:297mm;margin:18px auto;display:flex;justify-content:space-between;gap:12px}.print-actions a,.print-actions button{padding:10px 14px;border:0;border-radius:7px;background:#145b4e;color:#fff;font:700 12px Arial,sans-serif;text-decoration:none;cursor:pointer}.print-actions a{background:#506c70}.sheet{width:min(297mm,100%);min-height:210mm;margin:0 auto 20px;padding:16mm;background:#fff;box-shadow:0 8px 28px #193b3920}header{display:flex;justify-content:space-between;gap:20px;padding-bottom:14px;border-bottom:3px solid #138d72}h1{margin:4px 0;font-size:23px}.eyebrow{color:#138d72;font-size:10px;font-weight:800;text-transform:uppercase;letter-spacing:.1em}.meta{color:#6d8386;text-align:right}.note{margin:14px 0;color:#647a7c;font-size:10px}table{width:100%;border-collapse:collapse;table-layout:fixed}th,td{padding:7px 6px;border-bottom:1px solid #e1e9e6;vertical-align:top;overflow-wrap:anywhere}th{background:#eaf4ef;color:#315950;text-align:left;font-size:9px;text-transform:uppercase}td{font-size:10px}td strong,td small{display:block}td small{margin-top:3px;color:#6d8386}th.num,td.num{text-align:right;white-space:nowrap}.empty{text-align:center;color:#74888a;padding:24px}@page{size:A4 landscape;margin:12mm}@media print{body{background:#fff}.print-actions{display:none}.sheet{width:100%;min-height:0;margin:0;padding:0;box-shadow:none}thead{display:table-header-group}tr{break-inside:avoid}}@media(max-width:700px){.sheet{padding:18px;overflow-x:auto}table{min-width:900px}.meta{text-align:left}header{display:block}}
    </style>
</head>
<body>
    <div class="print-actions"><a href="{{ route('products.history', ['product' => $product, ...$filters]) }}">← Voltar ao histórico</a><button type="button" onclick="window.print()">Imprimir / guardar PDF</button></div>
    <main class="sheet">
        <header><div><span class="eyebrow">Histórico de movimentos do produto</span><h1>{{ $product->label }}</h1>@if($filters)<p>Período: {{ isset($filters['from']) ? \Carbon\Carbon::parse($filters['from'])->format('d/m/Y') : 'sem limite inicial' }} a {{ isset($filters['to']) ? \Carbon\Carbon::parse($filters['to'])->format('d/m/Y') : 'sem limite final' }}</p>@endif</div><div class="meta">Gerado em {{ now()->format('d/m/Y H:i') }}<br>{{ number_format($events->count(), 0, ',', '.') }} movimentos</div></header>
        <p class="note">Nas vendas e trocas, os saldos representam o total da empresa para este produto. “—” indica que não existe um saldo histórico fiável. As operações canceladas permanecem no histórico.</p>
        <table><colgroup><col style="width:12%"><col style="width:26%"><col style="width:8%"><col style="width:11%"><col style="width:11%"><col style="width:12%"><col style="width:12%"><col style="width:8%"></colgroup>
            <thead><tr><th>Data</th><th>Movimento</th><th class="num">Botijas</th><th class="num">Saldo anterior</th><th class="num">Saldo depois</th><th>Local</th><th>Utilizador</th><th>Estado</th></tr></thead>
            <tbody>@forelse($events as $event)
                <tr><td>{{ $event['date']->format('d/m/Y H:i') }}</td><td><strong>{{ $event['type'] }}</strong><small>{{ $event['description'] }}</small></td><td class="num">{{ $event['quantity'] < 0 ? '−' : '' }}{{ number_format(abs($event['quantity']), 0, ',', '.') }}</td>
                    <td class="num">@if($event['balanceBefore'] !== null || $event['emptyBefore'] !== null)@if($event['balanceBefore'] !== null)<small>Cheias: {{ number_format($event['balanceBefore'], 0, ',', '.') }}</small>@endif @if($event['emptyBefore'] !== null)<small>Vazias: {{ number_format($event['emptyBefore'], 0, ',', '.') }}</small>@endif @else—@endif</td>
                    <td class="num">@if($event['balanceAfter'] !== null || $event['emptyAfter'] !== null)@if($event['balanceAfter'] !== null)<small>Cheias: {{ number_format($event['balanceAfter'], 0, ',', '.') }}</small>@endif @if($event['emptyAfter'] !== null)<small>Vazias: {{ number_format($event['emptyAfter'], 0, ',', '.') }}</small>@endif @else—@endif</td>
                    <td>{{ $event['place'] }}</td><td>{{ $event['user'] }}</td><td>{{ $event['status'] }}</td></tr>
            @empty<tr><td colspan="8" class="empty">Ainda não há movimentos registados para este produto.</td></tr>@endforelse</tbody>
        </table>
    </main>
</body>
</html>
