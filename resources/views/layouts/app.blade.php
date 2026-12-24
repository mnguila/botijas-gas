<!doctype html>
<html lang="pt">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#102831">
    <title>@yield('title') · Botija POS</title>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ filemtime(public_path('css/app.css')) }}">
</head>
<body class="app-body">
<svg class="svg-sprite" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
    <symbol id="i-grid" viewBox="0 0 24 24"><rect x="3" y="3" width="8" height="8" rx="2"/><rect x="13" y="3" width="8" height="8" rx="2"/><rect x="3" y="13" width="8" height="8" rx="2"/><rect x="13" y="13" width="8" height="8" rx="2"/></symbol>
    <symbol id="i-box" viewBox="0 0 24 24"><path d="m3 7 9-4 9 4v10l-9 4-9-4V7Z"/><path d="m3 7 9 4 9-4M12 11v10"/></symbol>
    <symbol id="i-pin" viewBox="0 0 24 24"><path d="M20 10c0 5-8 11-8 11S4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.5"/></symbol>
    <symbol id="i-move" viewBox="0 0 24 24"><path d="M4 7h15m0 0-4-4m4 4-4 4M20 17H5m0 0 4-4m-4 4 4 4"/></symbol>
    <symbol id="i-receipt" viewBox="0 0 24 24"><path d="M5 3h14v18l-3-2-4 2-4-2-3 2V3Z"/><path d="M9 8h6M9 12h6"/></symbol>
    <symbol id="i-users" viewBox="0 0 24 24"><circle cx="9" cy="8" r="3"/><path d="M3 20v-2a6 6 0 0 1 12 0v2H3ZM17 5a3 3 0 0 1 0 6M17 14a6 6 0 0 1 4 6"/></symbol>
    <symbol id="i-customer" viewBox="0 0 24 24"><circle cx="12" cy="7" r="4"/><path d="M4 21v-2a8 8 0 0 1 16 0v2H4Z"/></symbol>
    <symbol id="i-file" viewBox="0 0 24 24"><path d="M6 2h8l5 5v15H6a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2Z"/><path d="M14 2v6h5M8 13h7M8 17h7"/></symbol>
    <symbol id="i-shield" viewBox="0 0 24 24"><path d="m12 2 8 4v6c0 5-3.5 8-8 10-4.5-2-8-5-8-10V6l8-4Z"/><path d="m9 12 2 2 4-4"/></symbol>
    <symbol id="i-exit" viewBox="0 0 24 24"><path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5M14 16l4-4-4-4M8 12h10"/></symbol>
    <symbol id="i-menu" viewBox="0 0 24 24"><path d="M4 7h16M4 12h16M4 17h16"/></symbol>
    <symbol id="i-bell" viewBox="0 0 24 24"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 8-3 9h18c0-1-3-2-3-9ZM10 21h4"/></symbol>
    <symbol id="i-flame" viewBox="0 0 24 24"><path d="M12 22c-5 0-8-3.4-8-7.6 0-3.3 2-5.9 4.7-8.5-.1 3 1.6 4.3 1.6 4.3C11 6.8 13.5 4.2 15 2c.4 3.8 5 6.7 5 12.4 0 4.2-3 7.6-8 7.6Z"/></symbol>
</svg>
<div class="app-shell">
    <aside class="sidebar" id="app-sidebar" aria-label="Menu principal">
        <a class="brand" href="{{ route('dashboard.index') }}" aria-label="Botija POS · dashboard"><span class="brand-mark"><svg><use href="#i-flame"/></svg></span><span class="brand-copy"><strong>botija<span>POS</span></strong><small>Mapulanguanhane</small></span></a>
        <nav class="nav" aria-label="Navegação principal">
            @foreach(config('navigation') as $group)
                @php
                    $visibleItems = collect($group['items'])->filter(function ($item) {
                        $keys = $item['permissions'] ?? (isset($item['permission']) ? [$item['permission']] : []);
                        return $keys === [] || collect($keys)->contains(fn ($permission) => auth()->user()->hasPermission($permission));
                    });
                @endphp
                @if($visibleItems->isNotEmpty())
                    <span class="nav-caption">{{ $group['label'] }}</span>
                    @foreach($visibleItems as $item)
                        <a class="{{ request()->routeIs($item['active']) ? 'active' : '' }}" href="{{ route($item['route']) }}" @if(request()->routeIs($item['active'])) aria-current="page" @endif><svg><use href="#{{ $item['icon'] }}"/></svg><span>{{ $item['label'] }}</span>@if(isset($item['badge']))<span class="nav-shortcut">{{ $item['badge'] }}</span>@endif</a>
                    @endforeach
                @endif
            @endforeach
            <span class="nav-caption">CONTA</span>
            <a class="{{ request()->routeIs('profile.*') ? 'active' : '' }}" href="{{ route('profile.show') }}" @if(request()->routeIs('profile.*')) aria-current="page" @endif><svg><use href="#i-users"/></svg><span>Meu perfil</span></a>
        </nav>
        <div class="sidebar-footer"><span class="online-dot"></span><span>Sistema operacional</span><small>BOTIJA POS</small></div>
    </aside>
    <button class="sidebar-scrim" type="button" data-sidebar-scrim aria-label="Fechar menu"></button>
    <div class="main-area">
        <header class="topbar">
            <div class="topbar-left"><button class="menu-toggle" type="button" data-menu-toggle aria-label="Abrir menu" aria-controls="app-sidebar" aria-expanded="false"><svg><use href="#i-menu"/></svg></button><div class="topbar-heading"><span>BOTIJA POS <span class="topbar-separator">/</span> @yield('title')</span><strong>@yield('title')</strong></div></div>
            <div class="topbar-right"><span class="topbar-date">{{ now()->format('d/m/Y') }}</span>
                @if($canViewDamageNotifications || $canViewDebtNotifications || $canViewSupplierOrderNotifications)
                    <details class="topbar-notifications" data-notifications>
                        <summary aria-label="{{ $notificationLabel }}" title="Notificações">
                            <svg aria-hidden="true"><use href="#i-bell"/></svg>
                            @if($notificationTotal > 0)<span class="notification-badge">{{ $notificationTotal > 99 ? '99+' : $notificationTotal }}</span>@endif
                        </summary>
                        <div class="notification-popover">
                            <strong>Notificações</strong>
                            @if($pendingDamageTotal > 0)
                                <h3>Botijas avariadas</h3>
                                <p><b>{{ number_format($pendingDamageTotal, 0, ',', '.') }}</b> {{ $pendingDamageTotal === 1 ? 'botija avariada aguarda' : 'botijas avariadas aguardam' }} reposição do fornecedor.</p>
                                <ul>@foreach($pendingDamageProducts as $product)
                                    <li><span>{{ $product->label }}</span><strong>{{ number_format($product->damaged_quantity, 0, ',', '.') }}</strong></li>
                                @endforeach</ul>
                                <a href="{{ route('damages.index') }}">Ver botijas avariadas</a>
                            @elseif($canViewDamageNotifications && $notificationTotal === 0)
                                <p>Não há botijas avariadas pendentes de reposição.</p>
                            @endif
                            @if($pendingStandDebtTotal > 0)
                                <h3>Botijas em dívida nas bancas</h3>
                                <p><b>{{ number_format($pendingStandDebtTotal, 0, ',', '.') }}</b> {{ $pendingStandDebtTotal === 1 ? 'botija continua' : 'botijas continuam' }} por regularizar.</p>
                                <ul>@foreach($pendingStandDebts as $debt)
                                    <li><span>{{ $debt->location?->name ?? 'Banca removida' }} · {{ $debt->product?->label ?? 'Produto removido' }}</span><strong>{{ number_format($debt->debt_quantity, 0, ',', '.') }}</strong></li>
                                @endforeach</ul>
                                <a href="{{ route('daily-closings.index') }}">Ver fechos das bancas</a>
                            @elseif($canViewDebtNotifications && $notificationTotal === 0 && !$canViewDamageNotifications)
                                <p>Não há botijas em dívida nas bancas.</p>
                            @endif
                            @if($pendingClosureTotal > 0)
                                <h3>Fechos diários pendentes</h3>
                                <p><b>{{ $pendingClosureTotal }}</b> {{ $pendingClosureTotal === 1 ? 'banca e dia por fechar' : 'bancas e dias por fechar' }}.</p>
                                <ul>@foreach($pendingClosures->take(6) as $pending)
                                    <li><a href="{{ route('daily-closings.index', ['date' => $pending->business_date, 'location_id' => $pending->location_id]) }}">{{ $pending->location?->name ?? 'Banca removida' }} · {{ \Carbon\Carbon::parse($pending->business_date)->format('d/m/Y') }}</a></li>
                                @endforeach</ul>
                                @if($pendingClosureTotal > 6)<p>Há mais {{ $pendingClosureTotal - 6 }} fechos pendentes no Dashboard.</p>@endif
                            @endif
                            @if($pendingSupplierOrderTotal > 0)
                                <h3>Encomendas ao fornecedor</h3>
                                <p><b>{{ $pendingSupplierOrderTotal }}</b> {{ $pendingSupplierOrderTotal === 1 ? 'encomenda aguarda' : 'encomendas aguardam' }} receção.</p>
                                <ul>@foreach($pendingSupplierOrders as $order)
                                    @php($outstanding = $order->items->sum(fn ($item) => $item->quantity - $item->received_quantity))
                                    <li><a href="{{ route('supplier-orders.show', $order) }}">Encomenda #{{ $order->id }} · por receber</a><strong>{{ number_format($outstanding, 0, ',', '.') }}</strong></li>
                                @endforeach</ul>
                                <a href="{{ route('supplier-orders.index') }}">Ver encomendas</a>
                            @elseif($canViewSupplierOrderNotifications && $notificationTotal === 0 && !$canViewDamageNotifications && !$canViewDebtNotifications)
                                <p>Não há encomendas pendentes.</p>
                            @endif
                        </div>
                    </details>
                @endif
                <a class="topbar-user" href="{{ route('profile.show') }}" title="Ver meu perfil"><span class="user-avatar">{{ mb_strtoupper(mb_substr(auth()->user()->name, 0, 1)) }}</span><span class="user-details"><strong>{{ auth()->user()->name }}</strong><small>{{ auth()->user()->salesLocation?->name ?? (auth()->user()->is_super_admin ? 'Administrador' : 'Equipa') }}</small></span></a><form class="logout-form" method="post" action="{{ route('logout') }}">@csrf<button type="submit" title="Terminar sessão" aria-label="Sair"><svg><use href="#i-exit"/></svg></button></form></div>
        </header>
        <main class="wrap" id="main-content">
            @if(session('success'))<div class="alert" role="status"><span class="alert-symbol">✓</span><span>{{ session('success') }}</span></div>@endif
            @if($errors->any())<div class="alert error" role="alert"><span class="alert-symbol">!</span><div><strong>Verifique os dados:</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div></div>@endif
            @yield('content')
        </main>
    </div>
</div>
<script>
const menuToggle = document.querySelector('[data-menu-toggle]');
const sidebarScrim = document.querySelector('[data-sidebar-scrim]');
function closeSidebar() { document.body.classList.remove('sidebar-open'); menuToggle?.setAttribute('aria-expanded', 'false'); }
menuToggle?.addEventListener('click', () => { const open = document.body.classList.toggle('sidebar-open'); menuToggle.setAttribute('aria-expanded', String(open)); });
sidebarScrim?.addEventListener('click', closeSidebar);
document.addEventListener('keydown', event => { if (event.key === 'Escape') closeSidebar(); });
const notifications = document.querySelector('[data-notifications]');
document.addEventListener('click', event => { if (notifications?.open && !notifications.contains(event.target)) notifications.open = false; });
document.addEventListener('keydown', event => { if (event.key === 'Escape' && notifications?.open) notifications.open = false; });
</script>
@stack('scripts')
</body>
</html>
