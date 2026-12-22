<?php
declare(strict_types=1);

namespace App\Services\Platform;

use App\Core\Database;
use App\Core\DbException;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Services\ActivityLogger;

/**
 * Subscription plans. Companies hold a SNAPSHOT of their plan (code, name,
 * price, limits), so editing a plan's price or limits changes what NEW
 * subscriptions get — existing companies keep the terms they signed up for
 * until they change plan. The plan code is immutable (it is the business key).
 */
final class PlanService
{
    private Database $db;

    public function __construct()
    {
        $this->db = Database::instance();
    }

    /** All plans with the number of companies currently subscribed. */
    public function all(): array
    {
        $plans = $this->db->find('plans', [], ['sort' => ['priceMonthly' => 1, 'code' => 1]]);
        $counts = [];
        foreach ($this->db->aggregate('tenants', [
            ['$group' => ['_id' => '$subscription.planId', 'n' => ['$sum' => 1],
                          'active' => ['$sum' => ['$cond' => [['$eq' => ['$status', 'active']], 1, 0]]]]],
        ]) as $g) {
            $counts[(string)$g['_id']] = $g;            // ObjectId → string key
        }
        return array_map(function ($p) use ($counts) {
            $c = $counts[(string)$p['_id']] ?? null;
            $row = Database::plain($p);
            $row['companies'] = $c['n'] ?? 0;
            $row['activeCompanies'] = $c['active'] ?? 0;
            return $row;
        }, $plans);
    }

    public function create(array $d): array
    {
        $doc = $this->document($d) + ['code' => $d['code'], 'createdAt' => Database::now()];
        try {
            $id = $this->db->insertOne('plans', $doc);
        } catch (DbException $e) {
            if ($e->isDuplicate()) {
                throw ValidationException::field('code', 'A plan with this code already exists.');
            }
            throw $e;
        }
        ActivityLogger::log('plan.created', "Plan \"{$d['name']}\" ({$d['code']}) created", 'plan', $id);
        return Database::plain($this->db->findById('plans', $id));
    }

    public function update(string $id, array $d): array
    {
        $oid = Database::id($id) ?? throw HttpException::notFound('Plan');
        $r = $this->db->updateOne('plans', ['_id' => $oid], ['$set' => $this->document($d) + ['updatedAt' => Database::now()]]);
        if ($r['matched'] === 0) {
            throw HttpException::notFound('Plan');
        }
        ActivityLogger::log('plan.updated', "Plan \"{$d['name']}\" updated (existing subscriptions keep their terms)", 'plan', $oid);
        return Database::plain($this->db->findById('plans', $oid));
    }

    /** Delete an unused plan; a plan that any company references can only be deactivated. */
    public function delete(string $id): void
    {
        $oid = Database::id($id) ?? throw HttpException::notFound('Plan');
        $plan = $this->db->findById('plans', $oid) ?? throw HttpException::notFound('Plan');
        $used = $this->db->count('tenants', ['$or' => [['subscription.planId' => $oid], ['subscriptionHistory.planCode' => $plan['code']]]]);
        if ($used > 0) {
            throw HttpException::conflict("This plan is used by $used compan" . ($used === 1 ? 'y' : 'ies') . '. Deactivate it instead, so new companies cannot choose it.');
        }
        $this->db->deleteOne('plans', ['_id' => $oid]);
        ActivityLogger::log('plan.deleted', "Plan \"{$plan['name']}\" ({$plan['code']}) deleted", 'plan', $oid);
    }

    private function document(array $d): array
    {
        return [
            'name' => $d['name'], 'description' => $d['description'] ?? null,
            'priceMonthly' => Database::money(Database::cents($d['price_monthly'])),
            'limits' => ['users' => (int)$d['max_users'], 'employees' => (int)$d['max_employees'], 'warehouses' => (int)$d['max_warehouses']],
            'isActive' => (bool)($d['is_active'] ?? false),
        ];
    }
}
