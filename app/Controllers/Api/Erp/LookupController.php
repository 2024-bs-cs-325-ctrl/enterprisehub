<?php
declare(strict_types=1);

namespace App\Controllers\Api\Erp;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\TenantContext;

/**
 * GET /api/lookups/{type} — small option lists for drop-downs. Each type needs
 * one of its listed permissions, so a drop-down never exposes data of a
 * module the user cannot see.
 */
final class LookupController
{
    use Concerns;

    private const ACCESS = [
        'roles'       => ['users.view', 'users.manage'],
        'users'       => ['users.view', 'audit.view'],
        'employees'   => ['hr.employees.view', 'users.manage', 'hr.attendance.manage', 'hr.leave.view', 'hr.payroll.view', 'hr.performance.manage', 'hr.departments.manage', 'inventory.manage'],
        'departments' => ['hr.employees.view', 'hr.departments.manage', 'procurement.request'],
        'warehouses'  => ['inventory.view', 'sales.view', 'procurement.view'],
        'categories'  => ['inventory.view'],
        'products'    => ['inventory.view', 'sales.view', 'procurement.view', 'procurement.request'],
        'customers'   => ['sales.view'],
        'suppliers'   => ['procurement.view'],
        'accounts'    => ['finance.view', 'finance.transactions', 'finance.manage'],
        'leave_types' => null,
    ];

    public function show(Request $req): Response
    {
        $type = (string)$req->param('type');
        if (!array_key_exists($type, self::ACCESS)) {
            throw HttpException::notFound('List');
        }
        if (self::ACCESS[$type] !== null && !TenantContext::canAny(...self::ACCESS[$type])) {
            throw HttpException::forbidden();
        }
        $tid = $this->tid();
        $db = $this->db();
        $q = is_string($req->query('q')) ? mb_substr(trim($req->query('q')), 0, 60) : '';
        $rx = $q !== '' ? Database::contains($q) : null;
        $all = $req->query('all') === '1';                         // include inactive (for filters)

        $rows = match ($type) {
            'roles' => $db->find('roles', ['tenantId' => $tid], ['sort' => ['name' => 1], 'projection' => ['name' => 1, 'isSystem' => 1]]),
            'users' => $db->find('users', ['tenantId' => $tid], ['sort' => ['name' => 1], 'projection' => ['name' => 1, 'email' => 1, 'status' => 1]]),
            'employees' => $db->aggregate('employees', [
                ['$match' => ['tenantId' => $tid] + ($all ? [] : ['status' => ['$ne' => 'terminated']]) + ($rx ? ['$or' => [['firstName' => $rx], ['lastName' => $rx], ['code' => $rx]]] : [])],
                ['$sort' => ['firstName' => 1, 'lastName' => 1]], ['$limit' => 1000],
                ['$project' => ['code' => 1, 'name' => ['$concat' => ['$firstName', ' ', '$lastName']], 'departmentId' => 1, 'status' => 1]],
            ]),
            'departments' => $db->find('departments', ['tenantId' => $tid] + ($all ? [] : ['isActive' => true]), ['sort' => ['name' => 1], 'projection' => ['code' => 1, 'name' => 1]]),
            'warehouses' => $db->find('warehouses', ['tenantId' => $tid] + ($all ? [] : ['isActive' => true]), ['sort' => ['code' => 1], 'projection' => ['code' => 1, 'name' => 1]]),
            'categories' => $db->find('categories', ['tenantId' => $tid], ['sort' => ['path' => 1], 'projection' => ['name' => 1, 'path' => 1, 'parentId' => 1]]),
            'products' => $db->find('products', ['tenantId' => $tid] + ($all ? [] : ['isActive' => true]) + ($rx ? ['$or' => [['sku' => $rx], ['name' => $rx]]] : []),
                ['sort' => ['sku' => 1], 'limit' => 1000, 'projection' => ['sku' => 1, 'name' => 1, 'unit' => 1, 'salePrice' => 1, 'avgCost' => 1, 'stock' => 1, 'totalQty' => 1]]),
            'customers' => $db->find('customers', ['tenantId' => $tid] + ($all ? [] : ['isActive' => true]) + ($rx ? ['$or' => [['code' => $rx], ['name' => $rx]]] : []),
                ['sort' => ['name' => 1], 'limit' => 1000, 'projection' => ['code' => 1, 'name' => 1, 'creditLimit' => 1]]),
            'suppliers' => $db->find('suppliers', ['tenantId' => $tid] + ($all ? [] : ['isActive' => true]),
                ['sort' => ['name' => 1], 'projection' => ['code' => 1, 'name' => 1, 'paymentTermsDays' => 1]]),
            'accounts' => $db->find('accounts', ['tenantId' => $tid] + ($all ? [] : ['isActive' => true, 'isGroup' => false]),
                ['sort' => ['code' => 1], 'projection' => ['code' => 1, 'name' => 1, 'type' => 1, 'systemKey' => 1, 'isGroup' => 1]]),
            'leave_types' => array_map(fn($l) => $l, TenantContext::tenant()['settings']['leaveTypes'] ?? []),
        };
        return Response::json(self::plain($rows));
    }
}
