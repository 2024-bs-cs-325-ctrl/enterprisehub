<?php
declare(strict_types=1);

namespace App\Services\Platform;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Mailer;
use App\Core\TenantContext;
use App\Core\ValidationException;
use App\Services\ActivityLogger;
use MongoDB\BSON\ObjectId;

/**
 * Company (tenant) lifecycle for platform administrators.
 *
 *   pending ──approve──▶ active ──suspend──▶ suspended ──reactivate──▶ active
 *      └──reject──▶ rejected          (pending/rejected companies can be deleted)
 *
 * Every transition is ONE conditional update ({_id, status: <expected>}), so
 * two administrators acting at the same time cannot both succeed and a stale
 * screen cannot, for example, "approve" a company that was meanwhile rejected.
 */
final class CompanyService
{
    private const TRANSITIONS = [
        'approve'    => ['from' => ['pending'],              'to' => 'active',    'reason' => false, 'verb' => 'approved'],
        'reject'     => ['from' => ['pending'],              'to' => 'rejected',  'reason' => true,  'verb' => 'rejected'],
        'suspend'    => ['from' => ['active'],               'to' => 'suspended', 'reason' => true,  'verb' => 'suspended'],
        'reactivate' => ['from' => ['suspended', 'rejected'], 'to' => 'active',   'reason' => false, 'verb' => 'reactivated'],
    ];

    private Database $db;

    public function __construct()
    {
        $this->db = Database::instance();
    }

    public function get(string $id): array
    {
        $oid = Database::id($id) ?? throw HttpException::notFound('Company');
        return $this->db->findById('tenants', $oid) ?? throw HttpException::notFound('Company');
    }

    /** Company document + owner + usage against plan limits (for the detail page). */
    public function detail(string $id): array
    {
        $t = $this->get($id);
        $tid = $t['_id'];
        $usage = [
            'users'      => $this->db->count('users', ['tenantId' => $tid, 'status' => 'active']),
            'employees'  => $this->db->count('employees', ['tenantId' => $tid, 'status' => ['$ne' => 'terminated']]),
            'warehouses' => $this->db->count('warehouses', ['tenantId' => $tid, 'isActive' => true]),
            'products'   => $this->db->count('products', ['tenantId' => $tid]),
            'customers'  => $this->db->count('customers', ['tenantId' => $tid]),
            'orders'     => $this->db->count('salesOrders', ['tenantId' => $tid]),
            'journal'    => $this->db->count('journalEntries', ['tenantId' => $tid]),
        ];
        $owner = $this->db->findOne('users', ['tenantId' => $tid, 'isOwner' => true],
            ['projection' => ['name' => 1, 'email' => 1, 'phone' => 1, 'lastLoginAt' => 1, 'status' => 1]]);
        $activity = $this->db->find('activityLogs', ['tenantId' => $tid], ['sort' => ['createdAt' => -1], 'limit' => 15,
            'projection' => ['action' => 1, 'description' => 1, 'actor' => 1, 'createdAt' => 1]]);
        $approver = !empty($t['approvedBy']) ? $this->db->findById('platformAdmins', $t['approvedBy'], [], ['projection' => ['name' => 1]]) : null;

        return Database::plain([
            'company' => $t, 'owner' => $owner, 'usage' => $usage, 'activity' => $activity,
            'approvedByName' => $approver['name'] ?? null, 'actions' => $this->allowedActions($t['status']),
        ]);
    }

    public function allowedActions(string $status): array
    {
        $a = array_keys(array_filter(self::TRANSITIONS, fn($t) => in_array($status, $t['from'], true)));
        if (in_array($status, ['pending', 'rejected'], true)) {
            $a[] = 'delete';
        }
        if (in_array($status, ['active', 'suspended'], true)) {
            $a[] = 'change-plan';
        }
        return $a;
    }

    /** approve | reject | suspend | reactivate */
    public function transition(string $id, string $action, ?string $reason): array
    {
        $rule = self::TRANSITIONS[$action] ?? throw HttpException::notFound('Action');
        if ($rule['reason'] && trim((string)$reason) === '') {
            throw ValidationException::field('reason', 'Please give a reason; it is shown to the company.');
        }
        $t = $this->get($id);
        $set = ['status' => $rule['to'], 'statusReason' => $rule['reason'] ? trim((string)$reason) : null, 'updatedAt' => Database::now()];
        if ($action === 'approve') {
            $set += ['approvedAt' => Database::now(), 'approvedBy' => TenantContext::adminId()];
        }

        $updated = $this->db->transaction(function (Database $db) use ($t, $rule, $set, $action) {
            $r = $db->updateOne('tenants', ['_id' => $t['_id'], 'status' => ['$in' => $rule['from']]], ['$set' => $set]);
            if ($r['matched'] === 0) {
                $now = $db->findById('tenants', $t['_id'], [], ['projection' => ['status' => 1]])['status'] ?? 'deleted';
                throw HttpException::conflict("This company is now \"$now\"; it cannot be {$rule['verb']}. Reload the page.");
            }
            $text = "Company \"{$t['name']}\" {$rule['verb']}" . (!empty($set['statusReason']) ? ": {$set['statusReason']}" : '');
            // logged under the company (actor = platform admin): visible in the company's
            // own activity and in the platform-wide log
            ActivityLogger::write($t['_id'], 'platform_admin', TenantContext::adminId(), "tenant.$action", $text, 'tenant', $t['_id'], TenantContext::admin()['name'] ?? null);
            return $db->findById('tenants', $t['_id']);
        });

        $this->notifyOwner($updated, $action);
        return Database::plain($updated);
    }

    /**
     * Move a company to another plan. The new plan's limits must cover current
     * usage; the subscription snapshot is replaced and the history keeps the
     * old one (closed) — prices of past periods never change retroactively.
     */
    public function changePlan(string $id, string $planCode): array
    {
        $t = $this->get($id);
        if (!in_array($t['status'], ['active', 'suspended'], true)) {
            throw HttpException::conflict('Only active or suspended companies can change plan.');
        }
        $plan = $this->db->findOne('plans', ['code' => $planCode, 'isActive' => true])
            ?? throw ValidationException::field('plan', 'The selected plan is not available.');
        if ($plan['code'] === $t['subscription']['planCode']) {
            throw ValidationException::field('plan', 'The company is already on this plan.');
        }
        $usage = [
            'users'      => $this->db->count('users', ['tenantId' => $t['_id'], 'status' => 'active']),
            'employees'  => $this->db->count('employees', ['tenantId' => $t['_id'], 'status' => ['$ne' => 'terminated']]),
            'warehouses' => $this->db->count('warehouses', ['tenantId' => $t['_id'], 'isActive' => true]),
        ];
        foreach ($usage as $k => $n) {
            if ($n > $plan['limits'][$k]) {
                throw ValidationException::field('plan', "The company has $n active $k but the {$plan['name']} plan allows {$plan['limits'][$k]}.");
            }
        }

        $now = Database::now();
        $updated = $this->db->transaction(function (Database $db) use ($t, $plan, $now) {
            // guard: the subscription must still be the one we read
            $r = $db->updateOne('tenants',
                ['_id' => $t['_id'], 'subscription.planCode' => $t['subscription']['planCode'], 'subscriptionHistory.endDate' => null],
                ['$set' => ['subscriptionHistory.$[open].endDate' => $now, 'subscriptionHistory.$[open].status' => 'expired', 'updatedAt' => $now]],
                ['arrayFilters' => [['open.endDate' => null]]]);
            if ($r['matched'] === 0) {
                throw HttpException::conflict('The subscription was changed meanwhile. Reload the page.');
            }
            $db->updateOne('tenants', ['_id' => $t['_id']], [
                '$set'  => ['subscription' => ['planId' => $plan['_id'], 'planCode' => $plan['code'], 'planName' => $plan['name'],
                                                'priceMonthly' => $plan['priceMonthly'], 'limits' => $plan['limits'], 'startDate' => $now]],
                '$push' => ['subscriptionHistory' => ['planCode' => $plan['code'], 'priceMonthly' => $plan['priceMonthly'],
                                                      'startDate' => $now, 'endDate' => null, 'status' => 'active']],
            ]);
            ActivityLogger::write($t['_id'], 'platform_admin', TenantContext::adminId(), 'tenant.plan_changed',
                "Company \"{$t['name']}\" moved from {$t['subscription']['planName']} to {$plan['name']}", 'tenant', $t['_id'], TenantContext::admin()['name'] ?? null);
            return $db->findById('tenants', $t['_id']);
        });
        return Database::plain($updated);
    }

    /** Permanently remove a pending/rejected company and everything it owns (one transaction). */
    public function delete(string $id): void
    {
        $t = $this->get($id);
        if (!in_array($t['status'], ['pending', 'rejected'], true)) {
            throw HttpException::conflict('Only pending or rejected companies can be deleted. Suspend an active company instead.');
        }
        $collections = $this->db->collectionNames();     // listCollections is not allowed inside a transaction
        $this->db->transaction(function (Database $db) use ($t, $collections) {
            $r = $db->deleteOne('tenants', ['_id' => $t['_id'], 'status' => ['$in' => ['pending', 'rejected']]]);
            if ($r === 0) {
                throw HttpException::conflict('The company status changed meanwhile. Reload the page.');
            }
            foreach ($collections as $coll) {
                if ($coll !== 'activityLogs') {           // keep the audit trail
                    $db->deleteMany($coll, ['tenantId' => $t['_id']]);
                }
            }
            $db->deleteMany('counters', ['_id' => new \MongoDB\BSON\Regex('^' . $t['_id'] . ':')]);
            ActivityLogger::log('tenant.deleted', "Company \"{$t['name']}\" ({$t['slug']}) and its data were deleted", 'tenant', $t['_id']);
        });
    }

    private function notifyOwner(array $t, string $action): void
    {
        $owner = $this->db->findOne('users', ['tenantId' => $t['_id'], 'isOwner' => true], ['projection' => ['name' => 1, 'email' => 1]]);
        if (!$owner) {
            return;
        }
        $login = rtrim((string)config('app.url'), '/') . '/login';
        $body = match ($action) {
            'approve'    => "Good news — {$t['name']} has been approved. Sign in with company code \"{$t['slug']}\":\n$login",
            'reject'     => "Your registration of {$t['name']} was not approved.\nReason: {$t['statusReason']}",
            'suspend'    => "The EnterpriseHub account of {$t['name']} has been suspended.\nReason: {$t['statusReason']}\nContact the platform administrator for help.",
            'reactivate' => "The EnterpriseHub account of {$t['name']} is active again. Sign in at:\n$login",
            default      => null,
        };
        if ($body !== null) {
            Mailer::send($owner['email'], "EnterpriseHub: {$t['name']} " . self::TRANSITIONS[$action]['verb'], "Hello {$owner['name']},\n\n$body\n");
        }
    }
}
