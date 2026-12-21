<?php

return [
    'permissions' => [
        'products.manage' => 'Gerir produtos e estoque',
        'locations.manage' => 'Gerir locais de venda',
        'allocations.manage' => 'Alocar botijas às bancas',
        'supplier-orders.request' => 'Criar pedidos de encomenda ao fornecedor',
        'supplier-orders.warehouse' => 'Confirmar receção de encomendas no armazém',
        'sales.wholesale.create' => 'Registar vendas a grosso',
        'sales.unit.create' => 'Registar vendas por unidade',
        'sales.closings.manage' => 'Registar e corrigir fecho diário das bancas',
        'sales.profit.view' => 'Ver margem de lucro das vendas',
        'sales.history.view' => 'Consultar histórico geral de vendas',
        'sales.points.assign' => 'Atribuir postos de venda a utilizadores',
        'documents.print' => 'Imprimir documentos e relatórios',
        'dashboard.stands.sales.view' => 'Ver vendas diárias por banca no dashboard',
        'damages.central.manage' => 'Registar e consultar avarias no armazém central',
        'expenses.create' => 'Registar despesas operacionais',
        'expenses.approve' => 'Anular despesas operacionais',
        'expenses.view' => 'Consultar despesas operacionais e relatórios',
        'expenses.daily.view' => 'Ver despesas diárias no dashboard',
        'expenses.monthly.view' => 'Ver despesas mensais no dashboard',
        'customers.manage' => 'Gerir clientes',
        'access.manage' => 'Gerir utilizadores e grupos',
        'access.grant.botijas' => 'Atribuir acessos da área Vendas de botijas',
        'access.grant.clientes' => 'Atribuir acessos da área Gestão de Clientes',
        'access.grant.acessos' => 'Atribuir acessos da área Gestão de acessos',
    ],
    'areas' => [
        'botijas' => [
            'name' => 'Vendas de botijas', 'grant' => 'access.grant.botijas',
            'sections' => [
                'Vendas' => ['sales.wholesale.create', 'sales.unit.create'],
                'Fecho diário das bancas' => ['sales.closings.manage'],
                'Histórico e resultados' => ['sales.history.view', 'sales.profit.view', 'dashboard.stands.sales.view', 'documents.print'],
                'Produtos e locais' => ['products.manage', 'locations.manage'],
                'Alocações' => ['allocations.manage'],
                'Encomendas ao fornecedor' => ['supplier-orders.request', 'supplier-orders.warehouse'],
                'Botijas avariadas' => ['damages.central.manage'],
                'Despesas operacionais' => ['expenses.create', 'expenses.approve', 'expenses.view', 'expenses.daily.view', 'expenses.monthly.view'],
                'Postos de venda' => ['sales.points.assign'],
            ],
        ],
        'clientes' => [
            'name' => 'Gestão de Clientes', 'grant' => 'access.grant.clientes',
            'sections' => ['Clientes' => ['customers.manage']],
        ],
        'acessos' => [
            'name' => 'Gestão de acessos', 'grant' => 'access.grant.acessos',
            'sections' => ['Utilizadores e grupos' => ['access.manage']],
        ],
    ],
];
