<!doctype html>
<html lang="pt">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Resumo diário de vendas · {{ \Carbon\Carbon::parse($date)->format('d/m/Y') }}</title>
    <style>
        *{box-sizing:border-box}body{margin:0;background:#edf2f0;color:#1d343b;font:13px/1.5 Arial,sans-serif}.actions{max-width:210mm;margin:18px auto;display:flex;justify-content:space-between;gap:10px}.actions a,.actions button{padding:10px 15px;border:0;border-radius:7px;background:#145b4e;color:#fff;font:700 12px Arial,sans-serif;text-decoration:none;cursor:pointer}.actions a{background:#546f72}.sheet{width:min(210mm,100%);min-height:297mm;margin:0 auto 20px;padding:18mm;background:#fff;box-shadow:0 8px 28px #193b3920}header{display:flex;justify-content:space-between;gap:20px;padding-bottom:17px;border-bottom:3px solid #138d72}.eyebrow{color:#138d72;font-size:11px;font-weight:800;letter-spacing:.1em;text-transform:uppercase}h1{margin:6px 0;font-size:25px;line-height:1.2}header p,.generated,.muted{color:#688083}.generated{text-align:right;white-space:nowrap}section{margin-top:28px;break-inside:avoid-page}h2{margin:0 0 10px;font-size:17px;color:#21443f}.meta{display:flex;flex-wrap:wrap;gap:12px;margin:0 0 12px;color:#617a7b;font-size:11px}.meta span{padding:6px 9px;border-radius:5px;background:#f1f7f4}table{width:100%;border-collapse:collapse}th{padding:9px 10px;background:#eaf4ef;color:#29574f;text-align:left;font-size:10px;text-transform:uppercase}td{padding:9px 10px;border-bottom:1px solid #e0e9e6}th.num,td.num{text-align:right;white-space:nowrap}tfoot td{border-top:2px solid #138d72;border-bottom:0;font-weight:800}.overall{display:flex;justify-content:space-between;margin-top:28px;padding:14px;background:#eaf4ef;border-radius:7px;font-size:16px;font-weight:800}.empty{padding:14px;color:#708486;background:#f7faf9;border-radius:6px}@page{size:A4;margin:0}@media print{body{background:#fff}.actions{display:none}.sheet{width:100%;min-height:0;margin:0;padding:17mm;box-shadow:none}thead{display:table-header-group}tr{break-inside:avoid}}@media(max-width:600px){.actions{margin:10px}.sheet{padding:20px}.generated{white-space:normal}header{display:block}}
    </style>
    <style>section h3{margin:16px 0 8px;color:#315950;font-size:13px}section .muted{margin:8px 0 0;font-size:10px}</style>
</head>
<body>
    <div class="actions"><a href="{{ route('daily-closings.index', ['date' => $date]) }}">← Voltar aos fechos</a><button type="button" onclick="window.print()">Imprimir / guardar PDF</button></div>
    <main class="sheet">
        <header><div><span class="eyebrow">Botija POS</span><h1>Resumo diário de vendas</h1><p>{{ \Carbon\Carbon::parse($date)->format('d/m/Y') }}{{ $standId ? ' · Banca atribuída' : ' · Todas as bancas e armazém central' }}</p></div><div class="generated">Gerado em {{ now()->format('d/m/Y H:i') }}<br>Impresso por: {{ auth()->user()->name }}</div></header>

        @forelse($stands as $row)
            <section>
                <h2>Banca · {{ $row['location']->name }}</h2>
                @if($row['closure'])<div class="meta"><span>Fecho concluído</span><span>Enviadas: {{ number_format($row['closure']->items->sum('sent_quantity'), 0, ',', '.') }}</span><span>Cheias devolvidas: {{ number_format($row['closure']->items->sum('full_return_quantity'), 0, ',', '.') }}</span><span>Vazias recebidas: {{ number_format($row['closure']->items->sum('empty_return_quantity') + $row['closure']->exchanges->sum('quantity'), 0, ',', '.') }}</span><span>Por devolver: {{ number_format($row['closure']->items->sum('debt_after_quantity'), 0, ',', '.') }}</span></div>@else<div class="meta"><span>Fecho ainda não registado</span></div>@endif
                @if($row['closure']?->exchanges->isNotEmpty())<div class="meta">@foreach($row['closure']->exchanges as $exchange)<span>Troca: {{ $exchange->soldProduct?->label ?? 'Produto removido' }} → {{ $exchange->returnedProduct?->label ?? 'Produto removido' }} vazia · {{ $exchange->quantity }}</span>@endforeach</div>@endif
                @if($row['closure'])
                    @php($soldItems = $row['closure']->items->filter(fn ($item) => $item->digital_sold_quantity + $item->sold_quantity > 0))
                    @if($soldItems->isNotEmpty())
                        <h3>Estoque da banca antes das vendas</h3>
                        <table><thead><tr><th>Produto</th><th class="num">Cheias</th><th class="num">Vazias</th><th class="num">Avariadas</th></tr></thead><tbody>
                            @foreach($soldItems as $item)<tr>
                                <td>{{ $item->product?->label ?? 'Produto removido' }}</td>
                                <td class="num">{{ $item->opening_full_quantity === null && $item->debt_after_quantity === null ? '—' : number_format($item->opening_full_quantity ?? ($item->digital_sold_quantity + $item->sold_quantity + $item->full_return_quantity + $item->debt_after_quantity), 0, ',', '.') }}</td>
                                <td class="num">{{ $item->opening_empty_quantity === null ? '—' : number_format($item->opening_empty_quantity, 0, ',', '.') }}</td>
                                <td class="num">{{ $item->opening_damaged_quantity === null ? '—' : number_format($item->opening_damaged_quantity, 0, ',', '.') }}</td>
                            </tr>@endforeach
                        </tbody></table>
                        <p class="muted">Saldos da banca antes das vendas do dia. As cheias excluem as avariadas. “—” indica que não há saldo histórico fiável.</p>
                    @endif
                @endif
                @if($row['sales']->isNotEmpty())
                    <table><thead><tr><th>Produto</th><th>Tipo de venda</th><th class="num">Botijas</th><th class="num">Valor</th></tr></thead><tbody>
                        @foreach($row['sales'] as $line)<tr><td>{{ $line['product'] }}</td><td>{{ $line['mode'] }}</td><td class="num">{{ number_format($line['quantity'], 0, ',', '.') }}</td><td class="num">{{ number_format($line['amount_cents'] / 100, 2, ',', '.') }} MT</td></tr>@endforeach
                    </tbody><tfoot><tr><td colspan="2">Total da banca</td><td class="num">{{ number_format($row['sales']->sum('quantity'), 0, ',', '.') }}</td><td class="num">{{ number_format($row['sales']->sum('amount_cents') / 100, 2, ',', '.') }} MT</td></tr></tfoot></table>
                @else<p class="empty">Sem vendas registadas nesta banca neste dia.</p>@endif
            </section>
        @empty
            <section><h2>Bancas</h2><p class="empty">Sem fechos ou vendas nas bancas neste dia.</p></section>
        @endforelse

        @if(!$standId)
            <section><h2>Armazém central · Vendas a grosso</h2>
                @if($wholesale->isNotEmpty())<table><thead><tr><th>Produto</th><th class="num">Cheias antes da 1.ª venda</th><th class="num">Botijas vendidas</th><th class="num">Valor</th></tr></thead><tbody>
                    @foreach($wholesale as $line)<tr><td>{{ $line['product'] }}</td><td class="num">{{ $line['company_stock_before'] === null ? '—' : number_format($line['company_stock_before'], 0, ',', '.') }}</td><td class="num">{{ number_format($line['quantity'], 0, ',', '.') }}</td><td class="num">{{ number_format($line['amount_cents'] / 100, 2, ',', '.') }} MT</td></tr>@endforeach
                </tbody><tfoot><tr><td>Total a grosso</td><td></td><td class="num">{{ number_format($wholesale->sum('quantity'), 0, ',', '.') }}</td><td class="num">{{ number_format($wholesale->sum('amount_cents') / 100, 2, ',', '.') }} MT</td></tr></tfoot></table><p class="muted">O saldo antes da venda a grosso representa todas as cheias desse produto na empresa, incluindo as bancas.</p>
                @else<p class="empty">Sem vendas a grosso neste dia.</p>@endif
            </section>
            @if($warehouseUnit->isNotEmpty())<section><h2>Armazém central · Vendas por unidade</h2><table><thead><tr><th>Produto</th><th>Tipo de venda</th><th class="num">Cheias antes da 1.ª venda</th><th class="num">Botijas vendidas</th><th class="num">Valor</th></tr></thead><tbody>
                @foreach($warehouseUnit as $line)<tr><td>{{ $line['product'] }}</td><td>{{ $line['mode'] }}</td><td class="num">{{ $line['company_stock_before'] === null ? '—' : number_format($line['company_stock_before'], 0, ',', '.') }}</td><td class="num">{{ number_format($line['quantity'], 0, ',', '.') }}</td><td class="num">{{ number_format($line['amount_cents'] / 100, 2, ',', '.') }} MT</td></tr>@endforeach
            </tbody><tfoot><tr><td colspan="3">Total por unidade</td><td class="num">{{ number_format($warehouseUnit->sum('quantity'), 0, ',', '.') }}</td><td class="num">{{ number_format($warehouseUnit->sum('amount_cents') / 100, 2, ',', '.') }} MT</td></tr></tfoot></table><p class="muted">O saldo antes da venda representa todas as cheias desse produto na empresa, incluindo as bancas.</p></section>@endif
        @endif
        <div class="overall"><span>Total de vendas do dia</span><span>{{ number_format($totalCents / 100, 2, ',', '.') }} MT</span></div>
        <p class="muted">Valores líquidos das vendas registadas, excluindo vendas canceladas e quantidades reembolsadas.</p>
    </main>
</body>
</html>
