<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\DbException;
use App\Core\ValidationException;
use MongoDB\BSON\ObjectId;

/**
 * Company self-registration as ONE multi-document transaction:
 * tenant (with settings and a plan snapshot) + roles + chart of accounts +
 * default department/warehouse + owner account. Any failure — including a
 * duplicate company code caught by the unique index — rolls back everything.
 */
final class RegistrationService
{
    /** @return array{tenant_id:string, user_id:string} */
    public function register(array $d): array
    {
        $db = Database::instance();
        $plan = $db->findOne('plans', ['code' => $d['plan'], 'isActive' => true]);
        if (!$plan) {
            throw ValidationException::field('plan', 'The selected plan is not available.');
        }

        try {
            [$tenantId, $userId] = $db->transaction(function (Database $db) use ($d, $plan) {
                $now = Database::now();
                $tenantId = new ObjectId();
                $prov = new TenantProvisioner($db);
                $db->insertOne('tenants', [
                    '_id' => $tenantId, 'name' => $d['company_name'], 'slug' => mb_strtolower($d['company_code']),
                    'email' => mb_strtolower($d['company_email']), 'phone' => $d['phone'] ?? null,
                    'address' => ['line' => null, 'city' => null, 'country' => $d['country'] ?? null], 'taxNumber' => null,
                    'status' => 'pending', 'statusReason' => null, 'approvedAt' => null, 'approvedBy' => null,
                    'settings' => $prov->settings(),
                    'subscription' => ['planId' => $plan['_id'], 'planCode' => $plan['code'], 'planName' => $plan['name'],
                                       'priceMonthly' => $plan['priceMonthly'], 'limits' => $plan['limits'], 'startDate' => $now],
                    'subscriptionHistory' => [['planCode' => $plan['code'], 'priceMonthly' => $plan['priceMonthly'],
                                               'startDate' => $now, 'endDate' => null, 'status' => 'active']],
                    'createdAt' => $now, 'updatedAt' => $now,
                ]);
                $roles = $prov->provision($tenantId);
                $userId = $db->insertOne('users', [
                    'tenantId' => $tenantId, 'name' => $d['owner_name'], 'email' => mb_strtolower($d['owner_email']),
                    'passwordHash' => password_hash($d['password'], PASSWORD_DEFAULT), 'phone' => $d['phone'] ?? null,
                    'isOwner' => true, 'status' => 'active', 'roleIds' => [$roles[$prov->ownerRole()]], 'employeeId' => null,
                    'lastLoginAt' => null, 'createdAt' => $now,
                ]);
                return [$tenantId, $userId];
            });
        } catch (DbException $e) {
            if ($e->isDuplicate() && $e->index() === 'uq_slug') {
                throw ValidationException::field('company_code', 'This company code is already taken.');
            }
            throw $e;
        }

        ActivityLogger::write($tenantId, 'system', null, 'tenant.registered',
            "Company \"{$d['company_name']}\" ({$d['company_code']}) registered; awaiting approval", 'tenant', $tenantId);

        return ['tenant_id' => (string)$tenantId, 'user_id' => (string)$userId];
    }
}
