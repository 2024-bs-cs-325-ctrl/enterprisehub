<?php
declare(strict_types=1);

namespace App\Controllers\Api\Erp;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\ListQuery;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\TenantContext;
use App\Core\Unique;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Services\ActivityLogger;
use App\Services\Erp\Audit;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\Regex;

/**
 * Company administration (Phase 6): user accounts, roles & permissions,
 * company settings, own profile, audit trail, notifications.
 */
final class AdminController
{
    use Concerns;

    // =================================================================== users
    public function users(Request $req): Response
    {
        $m = [];
        if (($s = $this->filter($req, 'status')) && in_array($s, ['active', 'inactive'], true)) {
            $m['status'] = $s;
        }
        if ($r = Database::id($this->filter($req, 'role'))) {
            $m['roleIds'] = $r;
        }
        return $this->search('name', 'email')->paged($req, 'users', ['name' => 'name', 'email' => 'email', 'status' => 'status', 'lastLogin' => 'lastLoginAt'], 'name', 'asc', $m, [
            ['$lookup' => ['from' => 'roles', 'localField' => 'roleIds', 'foreignField' => '_id', 'as' => 'r', 'pipeline' => [['$project' => ['name' => 1]]]]],
            ['$lookup' => ['from' => 'employees', 'localField' => 'employeeId', 'foreignField' => '_id', 'as' => 'e', 'pipeline' => [['$project' => ['code' => 1, 'firstName' => 1, 'lastName' => 1]]]]],
            ['$project' => ['name' => 1, 'email' => 1, 'phone' => 1, 'status' => 1, 'isOwner' => 1, 'lastLoginAt' => 1, 'createdAt' => 1, 'roleIds' => 1, 'employeeId' => 1,
                            'roles' => '$r.name', 'employee' => ['$first' => '$e']]],
        ]);
    }

    public function createUser(Request $req): Response
    {
        $d = Validator::make($req->body(), [
            'name' => 'required|string|max:120', 'email' => 'required|email|max:150', 'phone' => 'nullable|string|max:30',
            'password' => 'required|password', 'role_ids' => 'required|array', 'employee_id' => 'nullable|exists:employees',
        ], ['role_ids' => 'roles', 'employee_id' => 'employee']);
        $roleIds = $this->roleIds($d['role_ids']);
        $tid = $this->tid();
        $id = $this->db()->transaction(function () use ($d, $roleIds, $tid) {
            // limit check and insert in one transaction: two admins cannot both take the last seat
            if ($this->db()->count('users', ['tenantId' => $tid, 'status' => 'active']) >= $this->limit('users')) {
                throw HttpException::conflict("Your plan allows {$this->limit('users')} active users. Deactivate a user or ask for a plan upgrade.");
            }
            $doc = ['tenantId' => $tid, 'name' => $d['name'], 'email' => $d['email'], 'phone' => $d['phone'] ?? null,
                    'passwordHash' => password_hash($d['password'], PASSWORD_DEFAULT), 'isOwner' => false, 'status' => 'active',
                    'roleIds' => $roleIds, 'employeeId' => Database::id($d['employee_id'] ?? null), 'lastLoginAt' => null, 'createdAt' => Database::now()];
            $id = Unique::guard(fn() => $this->db()->insertOne('users', $doc), self::USER_UNIQUE);
            Audit::record('users', $id, 'insert', null, $doc);
            ActivityLogger::log('user.created', "User {$d['name']} ({$d['email']}) created", 'user', $id);
            return $id;
        });
        return Response::json(['id' => (string)$id], 'User created.', 201);
    }

    private const USER_UNIQUE = [
        'uq_tenant_email' => ['email', 'A user with this e-mail already exists in your company.'],
        'uq_tenant_employee' => ['employee_id', 'This employee already has a user account.'],
    ];

    public function updateUser(Request $req): Response
    {
        $u = $this->doc('users', $req->param('id'), 'User');
        $d = Validator::make($req->body(), [
            'name' => 'required|string|max:120', 'email' => 'required|email|max:150', 'phone' => 'nullable|string|max:30',
            'role_ids' => 'required|array', 'employee_id' => 'nullable|exists:employees',
        ], ['role_ids' => 'roles', 'employee_id' => 'employee']);
        $roleIds = $this->roleIds($d['role_ids']);
        if ($u['isOwner'] && !in_array((string)$this->ownerRoleId(), array_map('strval', $roleIds), true)) {
            throw ValidationException::field('role_ids', 'The company owner must keep the Company Admin role.');
        }
        if ((string)$u['_id'] === (string)TenantContext::userId() && !$this->grants($roleIds, 'users.manage')) {
            throw ValidationException::field('role_ids', 'You cannot remove your own permission to manage users.');
        }
        $set = ['name' => $d['name'], 'email' => $d['email'], 'phone' => $d['phone'] ?? null, 'roleIds' => $roleIds,
                'employeeId' => Database::id($d['employee_id'] ?? null), 'updatedAt' => Database::now()];
        Unique::guard(fn() => $this->db()->updateOne('users', ['_id' => $u['_id'], 'tenantId' => $this->tid()], ['$set' => $set]), self::USER_UNIQUE);
        Audit::record('users', $u['_id'], 'update', $u, $set + $u);
        ActivityLogger::log('user.updated', "User {$d['name']} updated", 'user', $u['_id']);
        return Response::json(null, "User saved. Permission changes apply on the user's next request.");
    }

    public function userStatus(Request $req): Response
    {
        $u = $this->doc('users', $req->param('id'), 'User');
        $d = Validator::make($req->body(), ['status' => 'required|in:active,inactive']);
        if ($d['status'] === 'inactive' && ($u['isOwner'] || (string)$u['_id'] === (string)TenantContext::userId())) {
            throw HttpException::conflict($u['isOwner'] ? 'The company owner cannot be deactivated.' : 'You cannot deactivate your own account.');
        }
        if ($d['status'] === 'active' && $u['status'] !== 'active'
            && $this->db()->count('users', ['tenantId' => $this->tid(), 'status' => 'active']) >= $this->limit('users')) {
            throw HttpException::conflict("Your plan allows {$this->limit('users')} active users.");
        }
        $this->db()->updateOne('users', ['_id' => $u['_id'], 'tenantId' => $this->tid()], ['$set' => ['status' => $d['status'], 'updatedAt' => Database::now()]]);
        $verb = $d['status'] === 'active' ? 'activated' : 'deactivated';
        Audit::record('users', $u['_id'], 'update', ['status' => $u['status']], ['status' => $d['status']]);
        ActivityLogger::log("user.$verb", "User {$u['name']} $verb", 'user', $u['_id']);
        return Response::json(null, "User $verb.");
    }

    /** An administrator sets a new password for a user (e.g. a forgotten one). */
    public function userPassword(Request $req): Response
    {
        $u = $this->doc('users', $req->param('id'), 'User');
        $d = Validator::make($req->body(), ['password' => 'required|password']);
        $this->db()->updateOne('users', ['_id' => $u['_id'], 'tenantId' => $this->tid()],
            ['$set' => ['passwordHash' => password_hash($d['password'], PASSWORD_DEFAULT), 'updatedAt' => Database::now()]]);
        ActivityLogger::log('user.password_set', "Password of {$u['name']} set by an administrator", 'user', $u['_id']);
        return Response::json(null, 'Password changed.');
    }

    /** @return list<ObjectId> validated role ids of this company */
    private function roleIds(array $ids): array
    {
        $oids = array_map(fn($i) => Database::id($i), $ids);
        if (!$oids || in_array(null, $oids, true)) {
            throw ValidationException::field('role_ids', 'Choose at least one valid role.');
        }
        $unique = array_values(array_unique(array_map('strval', $oids)));
        $oids = array_map(fn($s) => new ObjectId($s), $unique);
        if ($this->db()->count('roles', ['tenantId' => $this->tid(), '_id' => ['$in' => $oids]]) !== count($oids)) {
            throw ValidationException::field('role_ids', 'Choose at least one valid role.');
        }
        return $oids;
    }

    private function grants(array $roleIds, string $perm): bool
    {
        return $this->db()->exists('roles', ['tenantId' => $this->tid(), '_id' => ['$in' => $roleIds], 'permissions' => $perm]);
    }

    private function ownerRoleId(): ?ObjectId
    {
        return $this->db()->findOne('roles', ['tenantId' => $this->tid(), 'name' => 'Company Admin', 'isSystem' => true])['_id'] ?? null;
    }

    // =================================================================== roles
    public function roles(Request $req): Response
    {
        $roles = $this->db()->aggregate('roles', [
            ['$match' => ['tenantId' => $this->tid()]], ['$sort' => ['isSystem' => -1, 'name' => 1]],
            ['$lookup' => ['from' => 'users', 'localField' => '_id', 'foreignField' => 'roleIds', 'as' => 'u',
                           'pipeline' => [['$match' => ['tenantId' => $this->tid()]], ['$project' => ['_id' => 1]]]]],
            ['$set' => ['users' => ['$size' => '$u']]], ['$project' => ['u' => 0]],
        ]);
        return Response::json(self::plain($roles));
    }

    public function permissions(Request $req): Response
    {
        return Response::json(self::plain($this->db()->find('permissions', [], ['sort' => ['module' => 1, 'code' => 1], 'projection' => ['_id' => 0]])));
    }

    public function createRole(Request $req): Response
    {
        $d = $this->roleInput($req);
        $doc = ['tenantId' => $this->tid(), 'name' => $d['name'], 'description' => $d['description'] ?? null, 'isSystem' => false,
                'permissions' => $d['permissions'], 'createdAt' => Database::now()];
        $id = Unique::guard(fn() => $this->db()->insertOne('roles', $doc), ['uq_tenant_name' => ['name', 'A role with this name already exists.']]);
        Audit::record('roles', $id, 'insert', null, $doc);
        ActivityLogger::log('role.created', "Role {$d['name']} created with " . count($d['permissions']) . ' permissions', 'role', $id);
        return Response::json(['id' => (string)$id], 'Role created.', 201);
    }

    public function updateRole(Request $req): Response
    {
        $r = $this->doc('roles', $req->param('id'), 'Role');
        if ($r['isSystem'] && $r['name'] === 'Company Admin') {
            throw HttpException::conflict('The Company Admin role always has every permission and cannot be changed.');
        }
        $d = $this->roleInput($req);
        if ($r['isSystem'] && $d['name'] !== $r['name']) {
            throw ValidationException::field('name', 'Built-in roles cannot be renamed.');
        }
        if (!in_array('roles.manage', $d['permissions'], true) && $this->onlyVia($r['_id'], 'roles.manage')) {
            throw ValidationException::field('permissions', 'This would remove your own permission to manage roles.');
        }
        $set = ['name' => $d['name'], 'description' => $d['description'] ?? null, 'permissions' => $d['permissions'], 'updatedAt' => Database::now()];
        Unique::guard(fn() => $this->db()->updateOne('roles', ['_id' => $r['_id'], 'tenantId' => $this->tid()], ['$set' => $set]),
            ['uq_tenant_name' => ['name', 'A role with this name already exists.']]);
        Audit::record('roles', $r['_id'], 'update', $r, $set + $r);
        ActivityLogger::log('role.updated', "Role {$d['name']} updated (" . count($d['permissions']) . ' permissions)', 'role', $r['_id']);
        return Response::json(null, 'Role saved. Changes apply to its users immediately.');
    }

    public function deleteRole(Request $req): Response
    {
        $r = $this->doc('roles', $req->param('id'), 'Role');
        if ($r['isSystem']) {
            throw HttpException::conflict('Built-in roles cannot be deleted.');
        }
        if (($n = $this->db()->count('users', ['tenantId' => $this->tid(), 'roleIds' => $r['_id']])) > 0) {
            throw HttpException::conflict("$n user(s) have this role. Assign them another role first.");
        }
        $this->db()->deleteOne('roles', ['_id' => $r['_id'], 'tenantId' => $this->tid()]);
        Audit::record('roles', $r['_id'], 'delete', $r, null);
        ActivityLogger::log('role.deleted', "Role {$r['name']} deleted", 'role', $r['_id']);
        return Response::json(null, 'Role deleted.');
    }

    private function roleInput(Request $req): array
    {
        $d = Validator::make($req->body(), ['name' => 'required|string|max:60', 'description' => 'nullable|string|max:255', 'permissions' => 'nullable|array']);
        $codes = array_values(array_unique(array_filter((array)($d['permissions'] ?? []), 'is_string')));
        if (count($codes) !== count((array)($d['permissions'] ?? []))) {
            throw ValidationException::field('permissions', 'Unknown permission code.');
        }
        $valid = $codes ? $this->db()->distinct('permissions', 'code', ['code' => ['$in' => $codes]]) : [];
        if (count($valid) !== count($codes)) {
            throw ValidationException::field('permissions', 'Unknown permission code.');
        }
        sort($codes);
        $d['permissions'] = $codes;
        return $d;
    }

    /** True if the current user holds $perm only through role $roleId. */
    private function onlyVia(ObjectId $roleId, string $perm): bool
    {
        $me = $this->db()->findById('users', TenantContext::userId());
        if (!in_array((string)$roleId, array_map('strval', $me['roleIds']), true)) {
            return false;
        }
        $others = array_values(array_filter($me['roleIds'], fn($r) => (string)$r !== (string)$roleId));
        return !$others || !$this->grants($others, $perm);
    }

    // ================================================================ settings
    public function settings(Request $req): Response
    {
        return Response::json(self::plain($this->db()->findById('tenants', $this->tid(), [], ['projection' => ['subscriptionHistory' => 0, 'approvedBy' => 0]])));
    }

    public function updateSettings(Request $req): Response
    {
        $d = Validator::make($req->body(), [
            'name' => 'required|string|max:150', 'email' => 'required|email|max:150', 'phone' => 'nullable|string|max:30',
            'address_line' => 'nullable|string|max:255', 'city' => 'nullable|string|max:80', 'country' => 'nullable|string|max:80',
            'tax_number' => 'nullable|string|max:40', 'currency' => ['required', 'regex:/^[A-Z]{3}$/'], 'timezone' => 'nullable|string|max:64',
            'sales_tax_rate' => 'required|numeric|min:0|max:100', 'payroll_tax_rate' => 'required|numeric|min:0|max:100',
            'working_days_per_month' => 'required|integer|min:1|max:31', 'low_stock_alerts' => 'boolean',
        ]);
        if (!empty($d['timezone']) && !in_array($d['timezone'], \DateTimeZone::listIdentifiers(), true)) {
            throw ValidationException::field('timezone', 'Unknown time zone.');
        }
        $before = $this->db()->findById('tenants', $this->tid());
        $num = fn($v) => str_contains((string)$v, '.') ? (float)$v : (int)$v;
        $set = [
            'name' => $d['name'], 'email' => $d['email'], 'phone' => $d['phone'] ?? null, 'taxNumber' => $d['tax_number'] ?? null,
            'address' => ['line' => $d['address_line'] ?? null, 'city' => $d['city'] ?? null, 'country' => $d['country'] ?? null],
            'settings.currency' => $d['currency'], 'settings.timezone' => $d['timezone'] ?? null,
            'settings.salesTaxRate' => $num($d['sales_tax_rate']), 'settings.payrollTaxRate' => $num($d['payroll_tax_rate']),
            'settings.workingDaysPerMonth' => $d['working_days_per_month'], 'settings.lowStockAlerts' => (bool)($d['low_stock_alerts'] ?? false),
            'updatedAt' => Database::now(),
        ];
        $this->db()->updateOne('tenants', ['_id' => $this->tid()], ['$set' => $set]);
        $after = $this->db()->findById('tenants', $this->tid());
        $pick = fn($t) => ['name' => $t['name'], 'email' => $t['email'], 'phone' => $t['phone'] ?? null, 'address' => $t['address'] ?? null,
                           'taxNumber' => $t['taxNumber'] ?? null, 'settings' => array_diff_key($t['settings'], ['leaveTypes' => 1])];
        Audit::record('tenants', $this->tid(), 'update', $pick($before), $pick($after));
        ActivityLogger::log('settings.updated', 'Company profile and settings updated', 'tenant', $this->tid());
        return Response::json(null, 'Settings saved.');
    }

    /** Replace the leave types (existing ids are kept so balances and requests stay linked). */
    public function updateLeaveTypes(Request $req): Response
    {
        $rows = Validator::rows($req->input('leave_types'), 'leave_types', [
            'id' => 'nullable|string|max:24', 'name' => 'required|string|max:60', 'days_per_year' => 'required|integer|min:0|max:366', 'is_paid' => 'boolean',
        ], 1, 20);
        $t = $this->db()->findById('tenants', $this->tid());
        $byId = [];
        foreach ($t['settings']['leaveTypes'] as $lt) {
            $byId[(string)$lt['_id']] = $lt;
        }
        $names = [];
        $new = [];
        foreach ($rows as $i => $r) {
            $key = mb_strtolower($r['name']);
            if (isset($names[$key])) {
                throw ValidationException::field("leave_types.$i.name", 'Leave type names must be unique.');
            }
            $names[$key] = true;
            $id = !empty($r['id']) && isset($byId[$r['id']]) ? new ObjectId($r['id']) : new ObjectId();
            $new[] = ['_id' => $id, 'name' => $r['name'], 'daysPerYear' => $r['days_per_year'], 'isPaid' => (bool)($r['is_paid'] ?? false)];
        }
        $kept = array_map(fn($l) => (string)$l['_id'], $new);
        foreach (array_diff(array_keys($byId), $kept) as $rid) {
            if ($this->db()->exists('leaveRequests', ['tenantId' => $this->tid(), 'leaveTypeId' => new ObjectId($rid)])) {
                throw ValidationException::field('leave_types', "\"{$byId[$rid]['name']}\" is used by leave requests and cannot be removed.");
            }
        }
        $this->db()->updateOne('tenants', ['_id' => $this->tid()], ['$set' => ['settings.leaveTypes' => $new, 'updatedAt' => Database::now()]]);
        Audit::record('tenants', $this->tid(), 'update', ['leaveTypes' => $t['settings']['leaveTypes']], ['leaveTypes' => $new]);
        ActivityLogger::log('settings.leave_types', 'Leave types updated', 'tenant', $this->tid());
        return Response::json(null, 'Leave types saved.');
    }

    // ================================================================= profile
    public function profile(Request $req): Response
    {
        $u = $this->db()->findById('users', TenantContext::userId(), [], ['projection' => ['passwordHash' => 0]]);
        $emp = !empty($u['employeeId']) ? $this->db()->aggregate('employees', [
            ['$match' => ['_id' => $u['employeeId'], 'tenantId' => $this->tid()]],
            ['$lookup' => ['from' => 'departments', 'localField' => 'departmentId', 'foreignField' => '_id', 'as' => 'd', 'pipeline' => [['$project' => ['name' => 1]]]]],
            ['$project' => ['code' => 1, 'firstName' => 1, 'lastName' => 1, 'designation' => 1, 'hireDate' => 1, 'employmentType' => 1, 'department' => ['$first' => '$d.name']]],
        ])[0] ?? null : null;
        return Response::json(self::plain(['user' => $u, 'employee' => $emp, 'roles' => TenantContext::roles(), 'permissions' => TenantContext::permissions()]));
    }

    public function updateProfile(Request $req): Response
    {
        $d = Validator::make($req->body(), ['name' => 'required|string|max:120', 'phone' => 'nullable|string|max:30']);
        $this->db()->updateOne('users', ['_id' => TenantContext::userId(), 'tenantId' => $this->tid()],
            ['$set' => ['name' => $d['name'], 'phone' => $d['phone'] ?? null, 'updatedAt' => Database::now()]]);
        ActivityLogger::log('profile.updated', 'Profile updated', 'user', TenantContext::userId());
        return Response::json(null, 'Profile saved.');
    }

    public function changePassword(Request $req): Response
    {
        $d = Validator::make($req->body(), ['current_password' => 'required|string', 'password' => 'required|password|confirmed'],
            ['current_password' => 'current password', 'password' => 'new password']);
        $u = $this->db()->findById('users', TenantContext::userId());
        if (!password_verify($d['current_password'], $u['passwordHash'])) {
            throw ValidationException::field('current_password', 'The current password is incorrect.');
        }
        if (password_verify($d['password'], $u['passwordHash'])) {
            throw ValidationException::field('password', 'Choose a password different from the current one.');
        }
        $this->db()->updateOne('users', ['_id' => $u['_id'], 'tenantId' => $this->tid()],
            ['$set' => ['passwordHash' => password_hash($d['password'], PASSWORD_DEFAULT), 'updatedAt' => Database::now()]]);
        Session::regenerate();
        ActivityLogger::log('auth.password_changed', 'Password changed by the user', 'user', $u['_id']);
        return Response::json(['csrf_token' => csrf_token()], 'Password changed.');
    }

    // ================================================================== audit
    public function activity(Request $req): Response
    {
        $m = [];
        if (($a = $this->filter($req, 'action')) && preg_match('/^[a-z_.]{2,40}$/', $a)) {
            $m['action'] = new Regex('^' . preg_quote($a, '/'));
        }
        if ($u = Database::id($this->filter($req, 'user'))) {
            $m['actor.id'] = $u;
        }
        if ($range = (new ListQuery($req->query(), ['d' => 'createdAt'], 'd'))->range()) {
            $m['createdAt'] = $range;
        }
        return $this->search('description', 'actor.name')->paged($req, 'activityLogs', ['date' => 'createdAt', 'action' => 'action'], 'date', 'desc', $m,
            [['$project' => ['createdAt' => 1, 'action' => 1, 'description' => 1, 'actor' => 1, 'ip' => 1]]]);
    }

    /** Field-level changes (auditLogs), newest first. */
    public function audit(Request $req): Response
    {
        $m = [];
        if (($c = $this->filter($req, 'collection')) && preg_match('/^[A-Za-z]{2,40}$/', $c)) {
            $m['collection'] = $c;
        }
        return $this->paged($req, 'auditLogs', ['date' => 'createdAt'], 'date', 'desc', $m, [
            ['$lookup' => ['from' => 'users', 'localField' => 'changedBy', 'foreignField' => '_id', 'as' => 'u', 'pipeline' => [['$project' => ['name' => 1]]]]],
            ['$set' => ['changedByName' => ['$first' => '$u.name']]], ['$project' => ['u' => 0]],
        ]);
    }

    // =========================================================== notifications
    public function notifications(Request $req): Response
    {
        $m = ['userId' => TenantContext::userId()];
        if ($this->filter($req, 'unread') === '1') {
            $m['isRead'] = false;
        }
        return $this->paged($req, 'notifications', ['date' => 'createdAt'], 'date', 'desc', $m);
    }

    public function notificationCount(Request $req): Response
    {
        $f = ['tenantId' => $this->tid(), 'userId' => TenantContext::userId()];
        return Response::json([
            'unread' => $this->db()->count('notifications', $f + ['isRead' => false]),
            'latest' => self::plain($this->db()->find('notifications', $f, ['sort' => ['createdAt' => -1], 'limit' => 6])),
        ]);
    }

    public function readNotification(Request $req): Response
    {
        $id = Database::id($req->param('id')) ?? throw HttpException::notFound('Notification');
        $r = $this->db()->updateOne('notifications', ['_id' => $id, 'tenantId' => $this->tid(), 'userId' => TenantContext::userId()],
            ['$set' => ['isRead' => true, 'readAt' => Database::now()]]);
        if ($r['matched'] === 0) {
            throw HttpException::notFound('Notification');
        }
        return Response::json(null);
    }

    public function readAllNotifications(Request $req): Response
    {
        $r = $this->db()->updateMany('notifications', ['tenantId' => $this->tid(), 'userId' => TenantContext::userId(), 'isRead' => false],
            ['$set' => ['isRead' => true, 'readAt' => Database::now()]]);
        return Response::json(['updated' => $r['modified']], 'All notifications marked as read.');
    }
}
