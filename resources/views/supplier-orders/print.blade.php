<!doctype html>
<html lang="pt">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Nota de encomenda #{{ $order->id }}</title>
    <style>
        *{box-sizing:border-box}
        body{margin:0;background:#edf2f0;color:#1c3037;font:14px/1.5 Arial,sans-serif}
        .print-actions{max-width:210mm;margin:20px auto;display:flex;align-items:center;justify-content:space-between;gap:12px}
        .print-actions a,.print-actions button{padding:10px 16px;border:0;border-radius:7px;background:#145b4e;color:#fff;font:700 13px Arial,sans-serif;text-decoration:none;cursor:pointer}
        .print-actions a{background:#506c70}
        .sheet{width:min(210mm,100%);min-height:297mm;margin:0 auto 20px;padding:22mm 19mm;background:#fff;box-shadow:0 8px 28px #193b3920}
        header{display:flex;justify-content:space-between;gap:20px;align-items:start;padding-bottom:20px;border-bottom:3px solid #138d72}
        .brand{font-size:12px;font-weight:800;letter-spacing:.13em;color:#138d72;text-transform:uppercase}
        h1{margin:9px 0 0;font-size:26px;line-height:1.15}
        .number{text-align:right;font-size:18px;font-weight:800}
        .number small{display:block;margin-top:4px;color:#6b7e80;font-size:11px;font-weight:400}
        .meta{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin:26px 0 30px}
        .meta div{padding:12px 14px;background:#f3f8f6;border-radius:6px}
        .meta span{display:block;margin-bottom:5px;color:#6b7e80;font-size:11px;text-transform:uppercase;letter-spacing:.07em}
        .meta strong{font-size:14px}
        h2{margin:0 0 12px;font-size:16px}
        table{width:100%;border-collapse:collapse}
        th{padding:11px 12px;background:#eaf4ef;color:#29574f;text-align:left;font-size:11px;text-transform:uppercase;letter-spacing:.05em}
        td{padding:13px 12px;border-bottom:1px solid #dfe8e5;vertical-align:top}
        th:last-child,td:last-child{text-align:right;white-space:nowrap}
        .guides-table th:last-child,.guides-table td:last-child{text-align:left;white-space:normal}
        tfoot td{border-top:2px solid #138d72;border-bottom:0;font-weight:800}
        .footnote{margin:18px 0 0;color:#64777a;font-size:12px}
        .signatures{display:grid;grid-template-columns:1fr 1fr;gap:42px;margin-top:70px}
        .signatures div{padding-top:9px;border-top:1px solid #819692;text-align:center;color:#64777a;font-size:11px}
        @page{size:A4;margin:0}
        @media print{body{background:#fff}.print-actions{display:none}.sheet{width:100%;min-height:0;margin:0;padding:22mm 19mm;box-shadow:none}thead{display:table-header-group}tr{break-inside:avoid}}
        @media(max-width:600px){.print-actions{margin:12px}.sheet{padding:22px}.meta{grid-template-columns:1fr}.number{font-size:15px}h1{font-size:22px}}
    </style>
</head>
<body>
    <div class="print-actions"><a href="{{ route('supplier-orders.show', $order) }}">← Voltar à encomenda</a><button type="button" onclick="window.print()">Imprimir / guardar PDF</button></div>
    <main class="sheet">
        <header><div><span class="brand">Botija POS</span><h1>Nota de encomenda</h1></div><div class="number">N.º {{ str_pad((string) $order->id, 6, '0', STR_PAD_LEFT) }}<small>Reposição de botijas vazias</small></div></header>
        <div class="meta"><div><span>Data da encomenda</span><strong>{{ $order->created_at->format('d/m/Y H:i') }}</strong></div><div><span>Receção concluída</span><strong>{{ $order->received_at?->format('d/m/Y H:i') ?? 'Data não registada' }}</strong></div><div><span>Registada por</span><strong>{{ $order->createdBy?->name ?? 'Utilizador removido' }}</strong></div></div>
        <h2>Produtos recebidos</h2>
        <table><thead><tr><th>Produto</th><th>Quantidade de botijas vazias</th><th>Recebidas com gás</th></tr></thead>
            <tbody>@foreach($order->items->sortBy('id') as $item)<tr><td>{{ $item->product?->label ?? 'Produto removido' }}</td><td>{{ number_format($item->quantity, 0, ',', '.') }}</td><td>{{ number_format($item->received_quantity, 0, ',', '.') }}</td></tr>@endforeach</tbody>
            <tfoot><tr><td>Total</td><td>{{ number_format($order->items->sum('quantity'), 0, ',', '.') }}</td><td>{{ number_format($order->items->sum('received_quantity'), 0, ',', '.') }}</td></tr></tfoot>
        </table>
        <h2 style="margin-top:28px">Guias de entrega do fornecedor</h2>
        <table class="guides-table"><thead><tr><th>N.º da guia</th><th>Data da receção</th><th>Produtos e quantidades</th></tr></thead><tbody>
            @foreach($order->items->flatMap(fn ($item) => $item->receipts->map(fn ($receipt) => ['product' => $item->product?->label ?? 'Produto removido', 'receipt' => $receipt]))->groupBy(fn ($row) => $row['receipt']->supplier_guide_reference ?? 'Não registada anteriormente') as $guide => $rows)
                <tr><td>{{ $guide }}</td><td>{{ $rows->min(fn ($row) => $row['receipt']->received_at)?->format('d/m/Y') ?? '—' }}</td><td>@foreach($rows as $row){{ $row['product'] }}: {{ number_format($row['receipt']->quantity, 0, ',', '.') }}@unless($loop->last)<br>@endunless @endforeach</td></tr>
            @endforeach
        </tbody></table>
        <p class="footnote">Documento emitido após a receção completa da encomenda.</p>
        <div class="signatures"><div>Preparado por</div><div>Recebido por</div></div>
    </main>
</body>
</html>
