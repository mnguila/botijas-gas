<?php

return [
    [
        'label' => 'VISÃO GERAL',
        'items' => [
            ['label' => 'Dashboard', 'route' => 'dashboard.index', 'active' => 'dashboard.*', 'icon' => 'i-grid'],
        ],
    ],
    [
        'label' => 'VENDAS DE BOTIJAS',
        'items' => [
            ['label' => 'Venda por unidade', 'route' => 'sales.unit.index', 'active' => 'sales.unit.index', 'permission' => 'sales.unit.create', 'icon' => 'i-receipt'],
            ['label' => 'Venda a grosso', 'route' => 'sales.wholesale.index', 'active' => 'sales.wholesale.index', 'permission' => 'sales.wholesale.create', 'icon' => 'i-receipt'],
            ['label' => 'Fecho diário das bancas', 'route' => 'daily-closings.index', 'active' => 'daily-closings.*', 'permission' => 'sales.closings.manage', 'icon' => 'i-file'],
            ['label' => 'Histórico geral', 'route' => 'sales.history', 'active' => 'sales.history*', 'permission' => 'sales.history.view', 'icon' => 'i-file'],
            ['label' => 'Despesas operacionais', 'route' => 'expenses.index', 'active' => 'expenses.*', 'permissions' => ['expenses.create', 'expenses.approve', 'expenses.view'], 'icon' => 'i-receipt'],
            ['label' => 'Alocar às bancas', 'route' => 'allocations.index', 'active' => 'allocations.*', 'permission' => 'allocations.manage', 'icon' => 'i-move'],
            ['label' => 'Botijas avariadas', 'route' => 'damages.index', 'active' => 'damages.*', 'permissions' => ['damages.central.manage'], 'icon' => 'i-box'],
            ['label' => 'Encomendas ao fornecedor', 'route' => 'supplier-orders.index', 'active' => 'supplier-orders.*', 'permissions' => ['supplier-orders.request', 'supplier-orders.warehouse'], 'icon' => 'i-move'],
            ['label' => 'Produtos', 'route' => 'products.index', 'active' => 'products.*', 'permission' => 'products.manage', 'icon' => 'i-box'],
            ['label' => 'Locais de venda', 'route' => 'locations.index', 'active' => 'locations.*', 'permission' => 'locations.manage', 'icon' => 'i-pin'],
            ['label' => 'Atribuir postos', 'route' => 'sales.points.index', 'active' => 'sales.points.*', 'permission' => 'sales.points.assign', 'icon' => 'i-users'],
        ],
    ],
    [
        'label' => 'CLIENTES',
        'items' => [
            ['label' => 'Clientes', 'route' => 'customers.index', 'active' => 'customers.*', 'permission' => 'customers.manage', 'icon' => 'i-customer'],
        ],
    ],
    [
        'label' => 'GESTÃO DE ACESSOS',
        'items' => [
            ['label' => 'Utilizadores', 'route' => 'access.users', 'active' => 'access.users*', 'permission' => 'access.manage', 'icon' => 'i-users'],
            ['label' => 'Grupos e acessos', 'route' => 'access.groups', 'active' => 'access.groups*', 'permission' => 'access.manage', 'icon' => 'i-shield'],
        ],
    ],
];
