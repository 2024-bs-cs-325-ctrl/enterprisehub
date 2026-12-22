<?php
declare(strict_types=1);

namespace App\Controllers\Web;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\TenantContext;
use App\Core\View;

/** Company workspace home. All figures are read live from MongoDB for the session's tenant. */
final class DashboardController
{
    public function index(Request $req): Response
    {
        $db = Database::instance();
        $tid = TenantContext::requireTenantId();

        $usage = [
            'users'      => $db->count('users', ['tenantId' => $tid, 'status' => 'active']),
            'employees'  => $db->count('employees', ['tenantId' => $tid, 'status' => ['$ne' => 'terminated']]),
            'warehouses' => $db->count('warehouses', ['tenantId' => $tid, 'isActive' => true]),
            'accounts'   => $db->count('accounts', ['tenantId' => $tid]),
            'roles'      => $db->count('roles', ['tenantId' => $tid]),
        ];

        // permissions of the current user (union of their roles), grouped by module
        $perms = $db->find('permissions', ['code' => ['$in' => TenantContext::permissions()]], ['sort' => ['module' => 1, 'code' => 1]]);
        $grouped = [];
        foreach ($perms as $p) {
            $grouped[$p['module']][] = ['module' => $p['module'], 'code' => $p['code'], 'description' => $p['description']];
        }

        $activity = array_map(fn($a) => ['action' => $a['action'], 'description' => $a['description'], 'created_at' => Database::plain($a['createdAt'])],
            $db->find('activityLogs', ['tenantId' => $tid], ['sort' => ['createdAt' => -1], 'limit' => 8, 'projection' => ['action' => 1, 'description' => 1, 'createdAt' => 1]]));

        return View::page('dashboard/index', [
            'title'    => 'Dashboard',
            'tenant'   => TenantContext::tenant(),
            'user'     => TenantContext::user(),
            'roles'    => TenantContext::roles(),
            'usage'    => $usage,
            'grouped'  => $grouped,
            'activity' => $activity,
            'scripts'  => ['table.js', 'crud.js', 'erp/dashboard.js'],
            'charts'   => true,
        ]);
    }
}
