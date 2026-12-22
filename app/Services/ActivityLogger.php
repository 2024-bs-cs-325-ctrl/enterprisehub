<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Logger;
use App\Core\Request;
use App\Core\TenantContext;
use MongoDB\BSON\ObjectId;
use Throwable;

/**
 * Business-level activity log (activityLogs collection). Inside a transaction
 * the entry is part of the same unit of work, so an aborted operation leaves
 * no "it happened" entry behind.
 */
final class ActivityLogger
{
    /** Log on behalf of whoever is in the current context. */
    public static function log(string $action, string $description, ?string $entityType = null, ?ObjectId $entityId = null): void
    {
        if (TenantContext::isPlatformAdmin()) {
            $a = TenantContext::admin();
            self::write(null, 'platform_admin', TenantContext::adminId(), $action, $description, $entityType, $entityId, $a['name'] ?? null);
        } elseif (TenantContext::userId() !== null) {
            self::write(TenantContext::tenantId(), 'user', TenantContext::userId(), $action, $description, $entityType, $entityId, TenantContext::user()['name'] ?? null);
        } else {
            self::write(TenantContext::tenantId(), 'system', null, $action, $description, $entityType, $entityId);
        }
    }

    /** Log with an explicit actor (e.g. during login, before a context exists). */
    public static function write(?ObjectId $tenantId, string $actorType, ?ObjectId $actorId, string $action, string $description,
                                 ?string $entityType = null, ?ObjectId $entityId = null, ?string $actorName = null): void
    {
        try {
            $req = PHP_SAPI === 'cli' ? null : Request::capture();
            Database::instance()->insertOne('activityLogs', [
                'tenantId'    => $tenantId,
                'actor'       => ['type' => $actorType, 'id' => $actorId, 'name' => $actorName !== null ? mb_substr($actorName, 0, 150) : null],
                'action'      => mb_substr($action, 0, 60),
                'entity'      => $entityType ? ['type' => $entityType, 'id' => $entityId] : null,
                'description' => mb_substr($description, 0, 500),
                'ip'          => $req?->ip(),
                'userAgent'   => $req ? mb_substr((string)$req->userAgent(), 0, 255) : null,
                'createdAt'   => Database::now(),
            ]);
        } catch (Throwable $e) {
            // logging must never break the business operation
            if (Database::instance()->inTransaction()) {
                throw $e;      // inside a transaction the unit must abort consistently
            }
            Logger::error('Activity log failed: ' . $e->getMessage());
        }
    }
}
