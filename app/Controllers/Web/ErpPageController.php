<?php
declare(strict_types=1);

namespace App\Controllers\Web;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\TenantContext;
use App\Core\View;

/**
 * Company workspace pages (Phases 6–11). Every page is a server-rendered shell
 * (layout, navigation, CSRF token, page context); its data is loaded from the
 * JSON API by the module script, which enforces the same permissions again.
 *
 * PAGES: url => [page key, title, required permissions (any of; null = every
 * signed-in user), module script, needs Chart.js]
 */
final class ErpPageController
{
    public const PAGES = [
        // Phase 6 — company administration
        '/admin/users'               => ['users', 'Users', 'users.view,users.manage', 'admin'],
        '/admin/roles'               => ['roles', 'Roles & permissions', 'roles.manage', 'admin'],
        '/admin/settings'            => ['settings', 'Company settings', 'company.settings', 'admin'],
        '/admin/activity'            => ['activity', 'Activity & audit trail', 'audit.view', 'admin'],
        '/profile'                   => ['profile', 'My profile', null, 'admin'],
        '/notifications'             => ['notifications', 'Notifications', null, 'admin'],
        // Phase 7 — human resources
        '/hr/employees'              => ['employees', 'Employees', 'hr.employees.view', 'hr'],
        '/hr/employees/{id}'         => ['employee', 'Employee', 'hr.employees.view', 'hr'],
        '/hr/departments'            => ['departments', 'Departments', 'hr.employees.view,hr.departments.manage', 'hr'],
        '/hr/attendance'             => ['attendance', 'Attendance', 'hr.attendance.view', 'hr'],
        '/hr/leave'                  => ['leave', 'Leave requests', 'hr.leave.view', 'hr'],
        '/hr/payroll'                => ['payroll', 'Payroll', 'hr.payroll.view', 'hr'],
        '/hr/payroll/{id}'           => ['payrollRun', 'Payroll run', 'hr.payroll.view', 'hr'],
        '/hr/reviews'                => ['reviews', 'Performance reviews', 'hr.performance.view,hr.performance.manage', 'hr'],
        '/me'                        => ['me', 'My workspace', null, 'self'],
        // Phase 8 — inventory
        '/inventory/products'        => ['products', 'Products', 'inventory.view', 'inventory'],
        '/inventory/products/{id}'   => ['product', 'Product', 'inventory.view', 'inventory'],
        '/inventory/categories'      => ['categories', 'Categories', 'inventory.view', 'inventory'],
        '/inventory/warehouses'      => ['warehouses', 'Warehouses', 'inventory.view', 'inventory'],
        '/inventory/movements'       => ['movements', 'Stock movements', 'inventory.view', 'inventory'],
        '/inventory/transfers'       => ['transfers', 'Stock transfers', 'inventory.view', 'inventory'],
        '/inventory/valuation'       => ['valuation', 'Stock valuation', 'inventory.view', 'inventory', true],
        // Phase 9 — sales
        '/sales/customers'           => ['customers', 'Customers', 'sales.view', 'sales'],
        '/sales/orders'              => ['orders', 'Sales orders', 'sales.view', 'sales'],
        '/sales/orders/{id}'         => ['order', 'Sales order', 'sales.view', 'sales'],
        '/sales/invoices'            => ['invoices', 'Invoices & receivables', 'sales.view,sales.payments', 'sales', true],
        // Phase 10 — procurement
        '/procurement/suppliers'     => ['suppliers', 'Suppliers', 'procurement.view', 'procurement'],
        '/procurement/requests'      => ['requests', 'Purchase requests', 'procurement.view,procurement.request,procurement.approve', 'procurement'],
        '/procurement/orders'        => ['pos', 'Purchase orders', 'procurement.view', 'procurement'],
        '/procurement/orders/{id}'   => ['po', 'Purchase order', 'procurement.view', 'procurement'],
        '/procurement/invoices'      => ['supplierInvoices', 'Supplier invoices', 'procurement.view,procurement.payments', 'procurement'],
        // Phase 11 — finance and reports
        '/finance/accounts'          => ['accounts', 'Chart of accounts', 'finance.view', 'finance'],
        '/finance/accounts/{id}'     => ['ledger', 'Account ledger', 'finance.view', 'finance'],
        '/finance/journals'          => ['journals', 'Journal entries', 'finance.view', 'finance'],
        '/finance/statements'        => ['statements', 'Financial statements', 'finance.view', 'finance'],
        '/reports'                   => ['reports', 'Reports', 'reports.view', 'reports', true],
    ];

    /** Printable documents (Print / Save as PDF from the browser). */
    public const PRINTS = [
        '/sales/orders/{id}/print'       => ['invoice', 'sales.view'],
        '/procurement/orders/{id}/print' => ['purchaseOrder', 'procurement.view'],
    ];

    public static function register(Router $r): void
    {
        foreach (self::PRINTS as $url => [$doc, $perm]) {        // more specific than /{id}: register first
            $r->get($url, fn(Request $req) => self::print($doc, $req), ["perm:$perm"]);
        }
        foreach (self::PAGES as $url => $p) {
            $r->get($url, fn(Request $req) => self::page($url, $req), $p[2] ? ['perm:' . $p[2]] : []);
        }
    }

    private static function context(Request $req, string $page): array
    {
        $tenant = TenantContext::tenant();
        $user = TenantContext::user();
        $id = (string)($req->param('id') ?? '');
        if ($id !== '' && !preg_match('/^[a-f0-9]{24}$/', $id)) {
            throw HttpException::notFound('Page');
        }
        return [
            'page' => $page, 'id' => $id ?: null, 'today' => date('Y-m-d'),
            'currency' => $tenant['settings']['currency'] ?? 'PKR', 'company' => $tenant['name'], 'salesTaxRate' => (float)($tenant['settings']['salesTaxRate'] ?? 0),
            'userId' => (string)($user['id'] ?? ''), 'employeeId' => isset($user['employeeId']) ? (string)$user['employeeId'] : null,
            'perms' => TenantContext::permissions(),
            'leaveTypes' => array_values(array_map(fn($l) => ['id' => $l['id'], 'name' => $l['name'], 'isPaid' => $l['isPaid']], $tenant['settings']['leaveTypes'] ?? [])),
        ];
    }

    private static function page(string $url, Request $req): Response
    {
        [$key, $title, , $module] = self::PAGES[$url];
        $charts = self::PAGES[$url][4] ?? false;
        return View::page('erp/page', ['title' => $title, 'ctx' => self::context($req, $key),
            'scripts' => ['table.js', 'crud.js', "erp/$module.js"], 'charts' => $charts]);
    }

    private static function print(string $doc, Request $req): Response
    {
        return View::page('erp/print', ['title' => $doc === 'invoice' ? 'Invoice' : 'Purchase order', 'ctx' => self::context($req, $doc)], null);
    }
}
