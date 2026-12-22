<?php
declare(strict_types=1);

namespace App\Services\Erp;

use App\Core\Database;
use App\Core\TenantContext;
use MongoDB\BSON\ObjectId;

/** In-app notifications (bell in the top bar). Never fails the business operation. */
final class Notifier
{
    /** @param list<ObjectId> $userIds */
    public static function toUsers(array $userIds, string $type, string $title, string $message, ?string $link = null): void
    {
        $tid = TenantContext::requireTenantId();
        $now = Database::now();
        $docs = [];
        foreach (array_unique(array_map('strval', $userIds)) as $u) {
            $docs[] = ['tenantId' => $tid, 'userId' => new ObjectId($u), 'type' => $type, 'title' => mb_substr($title, 0, 150),
                       'message' => mb_substr($message, 0, 500), 'link' => $link, 'isRead' => false, 'readAt' => null, 'createdAt' => $now];
        }
        if ($docs) {
            Database::instance()->insertMany('notifications', $docs);
        }
    }

    /** Every active user whose roles grant $permission (multikey index roles.permissions). */
    public static function toPermission(string $permission, string $type, string $title, string $message, ?string $link = null, ?ObjectId $except = null): void
    {
        $db = Database::instance();
        $tid = TenantContext::requireTenantId();
        $roleIds = array_column($db->find('roles', ['tenantId' => $tid, 'permissions' => $permission], ['projection' => ['_id' => 1]]), '_id');
        if (!$roleIds) {
            return;
        }
        $filter = ['tenantId' => $tid, 'status' => 'active', 'roleIds' => ['$in' => $roleIds]];
        if ($except) {
            $filter['_id'] = ['$ne' => $except];
        }
        $users = array_column($db->find('users', $filter, ['projection' => ['_id' => 1]]), '_id');
        self::toUsers($users, $type, $title, $message, $link);
    }

    /** The user account linked to an employee (if any). */
    public static function toEmployee(ObjectId $employeeId, string $type, string $title, string $message, ?string $link = null): void
    {
        $u = Database::instance()->findOne('users', ['tenantId' => TenantContext::requireTenantId(), 'employeeId' => $employeeId, 'status' => 'active'],
            ['projection' => ['_id' => 1]]);
        if ($u) {
            self::toUsers([$u['_id']], $type, $title, $message, $link);
        }
    }
}
