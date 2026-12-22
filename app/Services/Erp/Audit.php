<?php
declare(strict_types=1);

namespace App\Services\Erp;

use App\Core\Database;
use App\Core\TenantContext;
use MongoDB\BSON\ObjectId;

/**
 * Field-level audit trail (auditLogs) for sensitive changes: salaries,
 * settings, roles, user accounts, prices, chart of accounts. Stores only the
 * fields that changed (before → after).
 */
final class Audit
{
    private const HIDDEN = ['passwordHash', 'updatedAt', 'createdAt'];

    public static function record(string $collection, ObjectId $id, string $action, ?array $before, ?array $after): void
    {
        if ($action === 'update' && $before !== null && $after !== null) {
            [$before, $after] = self::diff($before, $after);
            if (!$after && !$before) {
                return;
            }
        }
        foreach (self::HIDDEN as $h) {
            unset($before[$h], $after[$h]);
        }
        Database::instance()->insertOne('auditLogs', [
            'tenantId' => TenantContext::tenantId(), 'collection' => $collection, 'documentId' => $id, 'action' => $action,
            'before' => $before ?: null, 'after' => $after ?: null, 'changedBy' => TenantContext::userId(), 'createdAt' => Database::now(),
        ]);
    }

    /** @return array{0: array, 1: array} changed keys only */
    private static function diff(array $a, array $b): array
    {
        $before = $after = [];
        foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $k) {
            if (in_array($k, self::HIDDEN, true)) {
                continue;
            }
            $x = $a[$k] ?? null;
            $y = $b[$k] ?? null;
            if (json_encode(Database::plain($x)) !== json_encode(Database::plain($y))) {
                $before[$k] = $x;
                $after[$k] = $y;
            }
        }
        return [$before, $after];
    }
}
