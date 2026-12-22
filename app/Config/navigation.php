<?php
declare(strict_types=1);

/**
 * Sidebar navigation. An item is shown only if the user holds one of its
 * permissions ('perm' => null means every signed-in user). Items are added
 * here as their pages are implemented, so no link ever points to a missing page.
 */
return [
    'tenant' => [
        ['section' => 'Overview', 'items' => [
            ['label' => 'Dashboard', 'icon' => 'bi-grid-1x2', 'url' => '/dashboard', 'perm' => null],
            ['label' => 'My workspace', 'icon' => 'bi-person-workspace', 'url' => '/me', 'perm' => null],
            ['label' => 'Reports', 'icon' => 'bi-bar-chart-line', 'url' => '/reports', 'perm' => 'reports.view'],
        ]],
        ['section' => 'Sales', 'items' => [
            ['label' => 'Sales orders', 'icon' => 'bi-cart3', 'url' => '/sales/orders', 'perm' => 'sales.view'],
            ['label' => 'Invoices', 'icon' => 'bi-receipt', 'url' => '/sales/invoices', 'perm' => ['sales.view', 'sales.payments']],
            ['label' => 'Customers', 'icon' => 'bi-person-vcard', 'url' => '/sales/customers', 'perm' => 'sales.view'],
        ]],
        ['section' => 'Procurement', 'items' => [
            ['label' => 'Purchase requests', 'icon' => 'bi-clipboard-check', 'url' => '/procurement/requests', 'perm' => ['procurement.view', 'procurement.request', 'procurement.approve']],
            ['label' => 'Purchase orders', 'icon' => 'bi-truck', 'url' => '/procurement/orders', 'perm' => 'procurement.view'],
            ['label' => 'Supplier invoices', 'icon' => 'bi-file-earmark-text', 'url' => '/procurement/invoices', 'perm' => ['procurement.view', 'procurement.payments']],
            ['label' => 'Suppliers', 'icon' => 'bi-building', 'url' => '/procurement/suppliers', 'perm' => 'procurement.view'],
        ]],
        ['section' => 'Inventory', 'items' => [
            ['label' => 'Products', 'icon' => 'bi-box-seam', 'url' => '/inventory/products', 'perm' => 'inventory.view'],
            ['label' => 'Stock movements', 'icon' => 'bi-arrow-left-right', 'url' => '/inventory/movements', 'perm' => 'inventory.view'],
            ['label' => 'Transfers', 'icon' => 'bi-signpost-split', 'url' => '/inventory/transfers', 'perm' => 'inventory.view'],
            ['label' => 'Valuation', 'icon' => 'bi-cash-stack', 'url' => '/inventory/valuation', 'perm' => 'inventory.view'],
            ['label' => 'Categories', 'icon' => 'bi-diagram-3', 'url' => '/inventory/categories', 'perm' => 'inventory.view'],
            ['label' => 'Warehouses', 'icon' => 'bi-buildings', 'url' => '/inventory/warehouses', 'perm' => 'inventory.view'],
        ]],
        ['section' => 'Human resources', 'items' => [
            ['label' => 'Employees', 'icon' => 'bi-people', 'url' => '/hr/employees', 'perm' => 'hr.employees.view'],
            ['label' => 'Departments', 'icon' => 'bi-diagram-2', 'url' => '/hr/departments', 'perm' => ['hr.employees.view', 'hr.departments.manage']],
            ['label' => 'Attendance', 'icon' => 'bi-calendar-check', 'url' => '/hr/attendance', 'perm' => 'hr.attendance.view'],
            ['label' => 'Leave', 'icon' => 'bi-calendar2-week', 'url' => '/hr/leave', 'perm' => 'hr.leave.view'],
            ['label' => 'Payroll', 'icon' => 'bi-wallet2', 'url' => '/hr/payroll', 'perm' => 'hr.payroll.view'],
            ['label' => 'Performance', 'icon' => 'bi-star', 'url' => '/hr/reviews', 'perm' => ['hr.performance.view', 'hr.performance.manage']],
        ]],
        ['section' => 'Finance', 'items' => [
            ['label' => 'Chart of accounts', 'icon' => 'bi-list-columns', 'url' => '/finance/accounts', 'perm' => 'finance.view'],
            ['label' => 'Journal entries', 'icon' => 'bi-journal-bookmark', 'url' => '/finance/journals', 'perm' => 'finance.view'],
            ['label' => 'Statements', 'icon' => 'bi-file-earmark-bar-graph', 'url' => '/finance/statements', 'perm' => 'finance.view'],
        ]],
        ['section' => 'Administration', 'items' => [
            ['label' => 'Users', 'icon' => 'bi-person-gear', 'url' => '/admin/users', 'perm' => ['users.view', 'users.manage']],
            ['label' => 'Roles', 'icon' => 'bi-shield-lock', 'url' => '/admin/roles', 'perm' => 'roles.manage'],
            ['label' => 'Settings', 'icon' => 'bi-gear', 'url' => '/admin/settings', 'perm' => 'company.settings'],
            ['label' => 'Activity & audit', 'icon' => 'bi-journal-text', 'url' => '/admin/activity', 'perm' => 'audit.view'],
        ]],
    ],
    'platform' => [
        ['section' => 'Platform', 'items' => [
            ['label' => 'Overview', 'icon' => 'bi-speedometer2', 'url' => '/platform', 'perm' => null],
            ['label' => 'Companies', 'icon' => 'bi-buildings', 'url' => '/platform/companies', 'perm' => null],
            ['label' => 'Plans', 'icon' => 'bi-tags', 'url' => '/platform/plans', 'perm' => null],
            ['label' => 'Users', 'icon' => 'bi-people', 'url' => '/platform/users', 'perm' => null],
        ]],
        ['section' => 'Operations', 'items' => [
            ['label' => 'Activity log', 'icon' => 'bi-journal-text', 'url' => '/platform/activity', 'perm' => null],
            ['label' => 'Backups', 'icon' => 'bi-database-down', 'url' => '/platform/backups', 'perm' => null],
        ]],
    ],
];
