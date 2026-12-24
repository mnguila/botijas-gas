@extends('layouts.app')
@section('title', 'Dashboard')
@section('content')
<div class="dashboard-hero">
    <div>
        <span class="dashboard-eyebrow">Visão geral do negócio</span>
        <h2>{{ $canManageProducts ? 'Vendas de hoje' : 'Visão geral' }}</h2>
        <p>{{ $canManageProducts ? 'Veja as botijas vendidas hoje e o valor total das vendas.' : 'Aceda às áreas de trabalho disponíveis para a sua conta.' }}</p>
    </div>
    @if($dailySalesRevenueCents !== null)
        <div class="dashboard-hero-actions">
            <div class="dashboard-hero-sales">
                <span>Vendas de hoje{{ $assignedStand ? ' · '.$assignedStand->name : '' }}</span>
                <strong>{{ number_format($dailySalesRevenueCents / 100, 2, ',', '.') }} MT</strong>
                <small>{{ number_format($dailySalesQuantity, 0, ',', '.') }} botijas vendidas hoje</small>
            </div>
        </div>
    @endif
</div>

@if($pendingClosures->isNotEmpty())
<section class="dashboard-pending-closures" aria-labelledby="dashboard-pending-closures-title" role="status">
    <div><span class="dashboard-kicker">Atenção ao fecho</span><h3 id="dashboard-pending-closures-title">{{ $pendingClosures->count() }} {{ $pendingClosures->count() === 1 ? 'fecho diário pendente' : 'fechos diários pendentes' }}</h3><p>Estas bancas receberam botijas em dias anteriores e ainda não têm o fecho confirmado.</p></div>
    <ul>@foreach($pendingClosures as $pending)<li><span><strong>{{ $pending->location?->name ?? 'Banca removida' }}</strong> · {{ \Carbon\Carbon::parse($pending->business_date)->format('d/m/Y') }}</span><a href="{{ route('daily-closings.index', ['date' => $pending->business_date, 'location_id' => $pending->location_id]) }}">Abrir fecho →</a></li>@endforeach</ul>
</section>
@endif

@if($canViewDailyExpenses || $canViewMonthlyExpenses)
<section class="dashboard-panel" aria-labelledby="dashboard-expenses-title">
    <div class="dashboard-panel-heading"><div><span class="dashboard-kicker">Custos da atividade</span><h3 id="dashboard-expenses-title">Despesas Operacionais</h3></div>@if($canOpenExpenses)<a class="small-link" href="{{ route('expenses.index') }}">Ver despesas</a>@endif</div>
    <div class="dashboard-metrics">
        @if($canViewDailyExpenses)<div class="dashboard-metric featured"><span class="metric-label">Hoje</span><strong>{{ number_format($dailyExpenseCents / 100, 2, ',', '.') }} <small>MT</small></strong><span class="metric-help">Despesas registadas hoje</span></div>@endif
        @if($canViewMonthlyExpenses)<div class="dashboard-metric"><span class="metric-label">Este mês</span><strong>{{ number_format($monthlyExpenseCents / 100, 2, ',', '.') }} <small>MT</small></strong><span class="metric-help">Exclui despesas anuladas</span></div>@endif
    </div>
</section>
@endif

@if($assignedStand)
<section class="dashboard-panel dashboard-table-panel" aria-labelledby="assigned-stand-title">
    <div class="dashboard-panel-heading">
        <div><span class="dashboard-kicker">Posto atribuído</span><h3 id="assigned-stand-title">Botijas na {{ $assignedStand->name }}</h3></div>
        <span class="dashboard-hint">Saldo atual da banca</span>
    </div>
    <div class="dashboard-metrics dashboard-stand-metrics">
        <div class="dashboard-metric featured"><span class="metric-label">Disponíveis para venda</span><strong>{{ number_format($assignedStandAvailable, 0, ',', '.') }}</strong><span class="metric-help">Botijas com gás, sem as avariadas</span></div>
        <div class="dashboard-metric"><span class="metric-label">Botijas vazias</span><strong>{{ number_format($assignedStandEmpty, 0, ',', '.') }}</strong><span class="metric-help">Na banca</span></div>
        <div class="dashboard-metric"><span class="metric-label">Botijas avariadas</span><strong>{{ number_format($assignedStandDamaged, 0, ',', '.') }}</strong><span class="metric-help">Na banca, indisponíveis para venda</span></div>
    </div>
    <div class="tablewrap"><table class="dashboard-table">
        <thead><tr><th>Produto</th><th class="num">Com gás disponíveis</th><th class="num">Vazias</th><th class="num">Avariadas</th></tr></thead>
        <tbody>@forelse($assignedStandStocks as $stock)
            <tr><td><strong>{{ $stock->product?->label ?? 'Produto removido' }}</strong></td><td class="num">{{ number_format(max(0, $stock->available_quantity), 0, ',', '.') }}</td><td class="num">{{ number_format($stock->empty_quantity, 0, ',', '.') }}</td><td class="num">{{ number_format($stock->damaged_quantity, 0, ',', '.') }}</td></tr>
        @empty<tr><td colspan="4" class="muted">Ainda não há botijas alocadas a esta banca.</td></tr>@endforelse</tbody>
    </table></div>
</section>
@endif

@if($canViewStandOverview)
<section class="dashboard-panel" aria-labelledby="stand-overview-title">
    <div class="dashboard-panel-heading">
        <div><span class="dashboard-kicker">Estoque nas bancas</span><h3 id="stand-overview-title">Botijas alocadas por banca</h3></div>
        <span class="dashboard-hint">Saldos atuais</span>
    </div>
    @if($standOverview->isEmpty())
        <p class="muted">Ainda não há bancas ativas registadas.</p>
    @else
        <div class="dashboard-metrics dashboard-bank-metrics">
            @foreach($standOverview as $row)
                <article class="dashboard-metric dashboard-bank-card">
                    <span class="metric-label">{{ $row['location']->name }}</span>
                    <strong>{{ number_format($row['total'], 0, ',', '.') }} <small>botijas</small></strong>
                    <span class="metric-help">{{ number_format($row['available'], 0, ',', '.') }} disponíveis · {{ number_format($row['empty'], 0, ',', '.') }} vazias · {{ number_format($row['damaged'], 0, ',', '.') }} avariadas</span>
                    @if($canViewStandRevenue)<div class="dashboard-bank-sales"><span>Vendas de hoje</span><strong>{{ number_format($row['daily_revenue_cents'] / 100, 2, ',', '.') }} MT</strong></div>@endif
                    @if($row['stocks']->isNotEmpty())
                        <ul class="dashboard-bank-products">
                            @foreach($row['stocks'] as $stock)
                                <li><span>{{ $stock->product?->label ?? 'Produto removido' }}</span><b>{{ number_format($stock->quantity + $stock->empty_quantity, 0, ',', '.') }}</b></li>
                            @endforeach
                        </ul>
                    @else
                        <p class="metric-help">Sem botijas na banca.</p>
                    @endif
                </article>
            @endforeach
        </div>
    @endif
</section>
@endif

@if($canManageProducts)
<div class="dashboard-metrics">
    <div class="dashboard-metric featured">
        <span class="metric-label">Botijas no armazém central</span>
        <strong>{{ number_format($warehouseTotal, 0, ',', '.') }}</strong>
        <span class="metric-help">{{ number_format($warehouseFull, 0, ',', '.') }} com gás (inclui avariadas) + {{ number_format($warehouseEmpty, 0, ',', '.') }} vazias</span>
    </div>
    <div class="dashboard-metric">
        <span class="metric-label">Botijas disponíveis</span>
        <strong>{{ number_format($totalUnits, 0, ',', '.') }}</strong>
        <span class="metric-help">Sem as avariadas e as que estão em trânsito</span>
    </div>
    <div class="dashboard-metric">
        <span class="metric-label">Botijas vazias</span>
        <strong>{{ number_format($warehouseEmpty, 0, ',', '.') }}</strong>
        <span class="metric-help">No armazém central</span>
    </div>
    <div class="dashboard-metric">
        <span class="metric-label">Botijas avariadas</span>
        <strong>{{ number_format($damagedUnits, 0, ',', '.') }}</strong>
        <span class="metric-help">{{ number_format($damagedInvestmentCents / 100, 2, ',', '.') }} MT de investimento indisponível</span>
    </div>

</div>

@if($unpricedCount > 0)
    <div class="dashboard-warning" role="note">
        <strong>{{ $unpricedCount }} {{ $unpricedCount === 1 ? 'produto tem' : 'produtos têm' }} botijas sem custo do fornecedor.</strong>
        <span>Preencha o custo na página Produtos para que o investimento total reflite essas unidades.</span>
    </div>
@endif

@endif

@if($canManageProducts || $canViewSalesHistory)
<div class="dashboard-grid {{ $canManageProducts ? '' : 'dashboard-grid-single' }}">
    @if($canManageProducts)
    <section class="dashboard-panel">
        <div class="dashboard-panel-heading">
            <div><span class="dashboard-kicker">Destaques</span><h3>Maiores investimentos</h3></div>
            <span class="dashboard-hint">Até 6 produtos</span>
        </div>
        @forelse($topRows as $row)
            @php($product = $row['product'])
            <div class="investment-item">
                <div class="investment-item-heading"><strong>{{ $product->label }}</strong><span>{{ number_format($row['investment_cents'] / 100, 2, ',', '.') }} MT</span></div>
                <div class="investment-track"><div class="investment-fill" style="width: {{ $highestInvestmentCents > 0 ? round($row['investment_cents'] / $highestInvestmentCents * 100, 1) : 0 }}%"></div></div>
                <small>{{ number_format($product->quantity, 0, ',', '.') }} botijas físicas · {{ $totalInvestmentCents > 0 ? number_format($row['investment_cents'] / $totalInvestmentCents * 100, 1, ',', '.') : '0,0' }}% do investimento</small>
            </div>
        @empty
            <div class="dashboard-empty">Ainda não há produtos com quantidade e custo do fornecedor registados.</div>
        @endforelse
    </section>
    @endif

    <section class="dashboard-panel dashboard-purchased" aria-labelledby="top-purchased-title">
        <div class="dashboard-panel-heading"><div><span class="dashboard-kicker">Procura dos clientes</span><h3 id="top-purchased-title">Botijas mais compradas</h3></div></div>
        @if($canViewSalesHistory)
            <form method="GET" action="{{ route('dashboard.index') }}" class="dashboard-month-filter">
                <label for="dashboard-month">Mês</label>
                <input id="dashboard-month" type="month" name="month" value="{{ $month }}">
                <button type="submit">Ver</button>
            </form>
            @if($topPurchased->isNotEmpty())
                <div class="purchased-legend"><span><i class="purchased-key wholesale"></i> A grosso</span><span><i class="purchased-key unit"></i> Por unidade</span></div>
                <div class="purchased-chart">
                    @foreach($topPurchased as $row)
                        <div class="purchased-row">
                            <div class="purchased-heading"><strong>{{ $row['product']->label }}</strong><span>{{ number_format($row['total'], 0, ',', '.') }} botijas</span></div>
                            <div class="purchased-track" role="img" aria-label="{{ $row['product']->label }}: {{ $row['wholesale'] }} a grosso e {{ $row['unit'] }} por unidade">
                                <span class="purchased-bar wholesale" style="width: {{ $highestPurchased > 0 ? round($row['wholesale'] / $highestPurchased * 100, 2) : 0 }}%"></span>
                                <span class="purchased-bar unit" style="width: {{ $highestPurchased > 0 ? round($row['unit'] / $highestPurchased * 100, 2) : 0 }}%"></span>
                            </div>
                            <small>{{ number_format($row['wholesale'], 0, ',', '.') }} a grosso · {{ number_format($row['unit'], 0, ',', '.') }} por unidade</small>
                        </div>
                    @endforeach
                </div>
                <p class="muted">Quantidade vendida no mês, descontando cancelamentos e reembolsos realizados nesse mês.</p>
            @else
                <div class="dashboard-empty">Sem vendas de botijas para este mês.</div>
            @endif
        @else
            <div class="dashboard-empty">O gráfico está disponível para utilizadores com acesso ao histórico geral de vendas.</div>
        @endif
    </section>
</div>
@endif

@if($canManageProducts)
<section class="dashboard-panel dashboard-table-panel">
    <div class="dashboard-panel-heading"><div><span class="dashboard-kicker">Detalhamento</span><h3>Investimento por produto</h3></div><span class="dashboard-hint">{{ number_format($productCount, 0, ',', '.') }} produtos ativos</span></div>
    <div class="tablewrap"><table class="dashboard-table">
        <thead><tr><th>Produto</th><th class="num">Disponíveis</th><th class="num">Avariadas</th><th class="num">Custo fornecedor</th><th class="num">Investimento físico</th>@if($canViewSalesProfit)<th class="num">Lucro revendedor</th><th class="num">Lucro unidade</th>@endif<th class="num">Parte do total</th></tr></thead>
        <tbody>@forelse($rows as $row)
            @php($product = $row['product'])
            <tr>
                <td><strong>{{ $product->label }}</strong>@if($product->quantity > 0 && (float) $product->purchase_price <= 0) <span class="cost-warning">Sem custo</span>@endif</td>
                <td class="num">{{ number_format($row['available_quantity'], 0, ',', '.') }}</td>
                <td class="num">{{ number_format($row['damaged_quantity'], 0, ',', '.') }}</td>
                <td class="num">{{ number_format($product->purchase_price, 2, ',', '.') }} MT</td>
                <td class="num investment-value">{{ number_format($row['investment_cents'] / 100, 2, ',', '.') }} MT</td>
                @if($canViewSalesProfit)
                    <td class="num dashboard-profit-value">@if($row['reseller_profit_cents'] !== null){{ number_format($row['reseller_profit_cents'] / 100, 2, ',', '.') }} MT<small>Preço {{ number_format($product->reseller_price, 2, ',', '.') }} MT</small>@else — @endif</td>
                    <td class="num dashboard-profit-value">@if($row['unit_profit_cents'] !== null){{ number_format($row['unit_profit_cents'] / 100, 2, ',', '.') }} MT<small>Preço {{ number_format($product->unit_price, 2, ',', '.') }} MT</small>@else — @endif</td>
                @endif
                <td class="num">{{ $totalInvestmentCents > 0 ? number_format($row['investment_cents'] / $totalInvestmentCents * 100, 1, ',', '.') : '0,0' }}%</td>
            </tr>
        @empty<tr><td colspan="{{ $canViewSalesProfit ? 8 : 6 }}" class="dashboard-empty">Ainda não há produtos registados.</td></tr>@endforelse</tbody>
        <tfoot><tr><th>Total</th><th class="num">{{ number_format($totalUnits, 0, ',', '.') }}</th><th class="num">{{ number_format($damagedUnits, 0, ',', '.') }}</th><th></th><th class="num">{{ number_format($totalInvestmentCents / 100, 2, ',', '.') }} MT</th>@if($canViewSalesProfit)<th class="num">{{ number_format($resellerProfitCents / 100, 2, ',', '.') }} MT</th><th class="num">{{ number_format($unitProfitCents / 100, 2, ',', '.') }} MT</th>@endif<th class="num">{{ $totalInvestmentCents > 0 ? '100,0' : '0,0' }}%</th></tr></tfoot>
    </table></div>
</section>
@endif
@endsection
