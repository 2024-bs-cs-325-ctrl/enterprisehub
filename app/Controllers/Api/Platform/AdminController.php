<?php
declare(strict_types=1);

namespace App\Controllers\Api\Platform;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\ListQuery;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Services\ActivityLogger;
use App\Services\Platform\BackupService;
use App\Services\Platform\PlanService;
use App\Services\Platform\PlatformStats;

/** /api/platform — statistics, plans, users across companies, activity log, backups. */
final class AdminController
{
    // ------------------------------------------------------------- statistics
    public function stats(Request $req): Response
    {
        return Response::json((new PlatformStats())->overview());
    }

    // ------------------------------------------------------------------ plans
    public function plans(Request $req): Response
    {
        return Response::json((new PlanService())->all());
    }

    public function createPlan(Request $req): Response
    {
        $d = Validator::make($req->body(), ['code' => 'required|regex:/^[a-z0-9_-]{2,30}$/'] + self::planRules(), ['code' => 'plan code'] + self::planLabels());
        return Response::json((new PlanService())->create($d), 'Plan created.', 201);
    }

    public function updatePlan(Request $req): Response
    {
        $d = Validator::make($req->body(), self::planRules(), self::planLabels());
        return Response::json((new PlanService())->update((string)$req->param('id'), $d), 'Plan saved. Existing subscriptions keep their current terms.');
    }

    public function deletePlan(Request $req): Response
    {
        (new PlanService())->delete((string)$req->param('id'));
        return Response::json(null, 'Plan deleted.');
    }

    private static function planRules(): array
    {
        return [
            'name' => 'required|string|max:80', 'description' => 'nullable|string|max:255',
            'price_monthly' => 'required|decimal|min:0|max:9999999',
            'max_users' => 'required|integer|min:1|max:100000', 'max_employees' => 'required|integer|min:1|max:1000000',
            'max_warehouses' => 'required|integer|min:1|max:10000', 'is_active' => 'boolean',
        ];
    }

    private static function planLabels(): array
    {
        return ['price_monthly' => 'monthly price', 'max_users' => 'user limit', 'max_employees' => 'employee limit', 'max_warehouses' => 'warehouse limit'];
    }

    // ------------------------------------------------------------------ users
    /** All user accounts of all companies (never the password hash). */
    public function users(Request $req): Response
    {
        $q = new ListQuery($req->query(), ['name' => 'name', 'email' => 'email', 'status' => 'status', 'lastLogin' => 'lastLoginAt', 'created' => 'createdAt'], 'name', 'asc');
        $match = [];
        if ($q->search !== '') {
            $rx = Database::contains($q->search);
            $match['$or'] = [['name' => $rx], ['email' => $rx]];
        }
        if (($s = $q->filter('status')) && in_array($s, ['active', 'inactive'], true)) {
            $match['status'] = $s;
        }
        if ($t = $q->filter('company')) {
            $match['tenantId'] = Database::id($t) ?? throw HttpException::notFound('Company');
        }
        $r = $q->aggregate('users', $match, [
            ['$lookup' => ['from' => 'tenants', 'localField' => 'tenantId', 'foreignField' => '_id', 'as' => 't',
                           'pipeline' => [['$project' => ['name' => 1, 'slug' => 1, 'status' => 1]]]]],
            ['$lookup' => ['from' => 'roles', 'localField' => 'roleIds', 'foreignField' => '_id', 'as' => 'r', 'pipeline' => [['$project' => ['name' => 1]]]]],
            ['$project' => ['name' => 1, 'email' => 1, 'status' => 1, 'isOwner' => 1, 'lastLoginAt' => 1, 'createdAt' => 1,
                            'company' => ['$first' => '$t.name'], 'companyCode' => ['$first' => '$t.slug'], 'companyStatus' => ['$first' => '$t.status'],
                            'roles' => '$r.name']],
        ]);
        return Response::json($r['data'], null, 200, $r['meta']);
    }

    /** POST /users/{id}/status — lock or unlock an account (e.g. a compromised one). */
    public function userStatus(Request $req): Response
    {
        $d = Validator::make($req->body(), ['status' => 'required|in:active,inactive']);
        $id = Database::id((string)$req->param('id')) ?? throw HttpException::notFound('User');
        $db = Database::instance();
        $u = $db->findById('users', $id, [], ['projection' => ['name' => 1, 'email' => 1, 'tenantId' => 1]]) ?? throw HttpException::notFound('User');
        $db->updateOne('users', ['_id' => $id], ['$set' => ['status' => $d['status'], 'updatedAt' => Database::now()]]);
        $verb = $d['status'] === 'active' ? 'activated' : 'deactivated';
        ActivityLogger::write($u['tenantId'], 'platform_admin', \App\Core\TenantContext::adminId(), "user.$verb",
            "User {$u['name']} ({$u['email']}) $verb by the platform administrator", 'user', $id, \App\Core\TenantContext::admin()['name'] ?? null);
        return Response::json(['id' => (string)$id, 'status' => $d['status']], "User $verb.");
    }

    // --------------------------------------------------------------- activity
    public function activity(Request $req): Response
    {
        $q = new ListQuery($req->query(), ['date' => 'createdAt', 'action' => 'action'], 'date');
        $match = [];
        if ($q->search !== '') {
            $match['description'] = Database::contains($q->search);
        }
        if ($t = $q->filter('company')) {
            $match['tenantId'] = $t === 'platform' ? null : (Database::id($t) ?? throw HttpException::notFound('Company'));
        }
        if (($a = $q->filter('actor')) && in_array($a, ['user', 'platform_admin', 'system'], true)) {
            $match['actor.type'] = $a;
        }
        if (($p = $q->filter('action')) && preg_match('/^[a-z_.]{2,40}$/', $p)) {
            $match['action'] = new \MongoDB\BSON\Regex('^' . preg_quote($p, '/'));
        }
        $range = [];
        foreach (['from' => '$gte', 'to' => '$lte'] as $k => $op) {
            $v = $req->query($k);
            if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                $range[$op] = Database::date($v . ($k === 'to' ? ' 23:59:59' : ' 00:00:00'));
            }
        }
        if ($range) {
            $match['createdAt'] = $range;
        }
        $r = $q->aggregate('activityLogs', $match, [
            ['$lookup' => ['from' => 'tenants', 'localField' => 'tenantId', 'foreignField' => '_id', 'as' => 't', 'pipeline' => [['$project' => ['name' => 1]]]]],
            ['$project' => ['createdAt' => 1, 'action' => 1, 'description' => 1, 'actor' => 1, 'ip' => 1, 'company' => ['$first' => '$t.name'], 'tenantId' => 1]],
        ]);
        return Response::json($r['data'], null, 200, $r['meta']);
    }

    /** Small list for company filters (id + name). */
    public function companyOptions(Request $req): Response
    {
        return Response::json(Database::plain(Database::instance()->find('tenants', [], ['sort' => ['name' => 1], 'projection' => ['name' => 1, 'slug' => 1, 'status' => 1]])));
    }

    // ---------------------------------------------------------------- backups
    public function backups(Request $req): Response
    {
        return Response::json((new BackupService())->list());
    }

    public function createBackup(Request $req): Response
    {
        $d = Validator::make($req->body(), ['scope' => 'required|in:full,tenant', 'tenant_id' => 'nullable|string|max:24'], ['tenant_id' => 'company']);
        if ($d['scope'] === 'tenant' && empty($d['tenant_id'])) {
            throw \App\Core\ValidationException::field('tenant_id', 'Choose the company to back up.');
        }
        $b = (new BackupService())->create($d['scope'], $d['tenant_id'] ?? null);
        return Response::json($b, 'Backup created: ' . basename($b['file']) . '.', 201);
    }

    public function deleteBackup(Request $req): Response
    {
        (new BackupService())->delete((string)$req->param('id'));
        return Response::json(null, 'Backup deleted.');
    }
}
