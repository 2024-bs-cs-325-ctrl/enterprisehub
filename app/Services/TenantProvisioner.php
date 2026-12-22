<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use MongoDB\BSON\ObjectId;

/**
 * Creates the starting data of a new company: roles (with permission codes
 * embedded), chart of accounts, default department and warehouse. Must run
 * inside the caller's transaction so a failure leaves nothing behind.
 */
final class TenantProvisioner
{
    private array $cfg;

    public function __construct(private Database $db)
    {
        $this->cfg = require APP_PATH . '/Config/provisioning.php';
    }

    /** Settings document (with generated leave-type ids) for tenants.settings. */
    public function settings(): array
    {
        $leaveTypes = array_map(fn($l) => ['_id' => new ObjectId(), 'name' => $l[0], 'daysPerYear' => $l[1], 'isPaid' => $l[2]], $this->cfg['leave_types']);
        return $this->cfg['settings'] + ['leaveTypes' => $leaveTypes];
    }

    /** @return array<string, ObjectId> role name => id */
    public function provision(ObjectId $tenantId): array
    {
        $now = Database::now();
        $allCodes = $this->db->distinct('permissions', 'code');

        $roleIds = [];
        $roles = [];
        foreach ($this->cfg['roles'] as $name => [$description, $grants]) {
            $codes = [];
            foreach ($grants as $g) {
                $codes = array_merge($codes, match (true) {
                    $g === '*'                  => $allCodes,
                    str_ends_with($g, '.*')     => array_values(array_filter($allCodes, fn($c) => str_starts_with($c, substr($g, 0, -1)))),
                    in_array($g, $allCodes, true) => [$g],
                    default                     => throw new \LogicException("Unknown permission in provisioning: $g"),
                });
            }
            $roleIds[$name] = new ObjectId();
            $roles[] = ['_id' => $roleIds[$name], 'tenantId' => $tenantId, 'name' => $name, 'description' => $description,
                        'isSystem' => true, 'permissions' => array_values(array_unique($codes)), 'createdAt' => $now];
        }
        $this->db->insertMany('roles', $roles);

        $byCode = [];
        $accounts = [];
        foreach ($this->cfg['accounts'] as [$code, $name, $type, $parent, $key, $isGroup]) {
            $byCode[$code] = new ObjectId();
            $accounts[] = ['_id' => $byCode[$code], 'tenantId' => $tenantId, 'code' => $code, 'name' => $name, 'type' => $type,
                           'parentId' => $parent ? $byCode[$parent] : null, 'isGroup' => $isGroup, 'systemKey' => $key,
                           'isActive' => true, 'createdAt' => $now];
        }
        $this->db->insertMany('accounts', $accounts);

        [$dc, $dn] = $this->cfg['department'];
        $this->db->insertOne('departments', ['tenantId' => $tenantId, 'code' => $dc, 'name' => $dn, 'description' => null,
                                             'managerId' => null, 'isActive' => true, 'createdAt' => $now]);
        [$wc, $wn] = $this->cfg['warehouse'];
        $this->db->insertOne('warehouses', ['tenantId' => $tenantId, 'code' => $wc, 'name' => $wn, 'address' => null,
                                            'managerId' => null, 'isActive' => true, 'createdAt' => $now]);
        return $roleIds;
    }

    public function ownerRole(): string
    {
        return $this->cfg['owner_role'];
    }
}
