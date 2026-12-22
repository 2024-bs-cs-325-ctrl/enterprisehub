<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Turns a unique-index violation (E11000) into a field error the form can
 * show. The database is the authority on uniqueness (no check-then-insert
 * race); this only translates its answer.
 *
 *   Unique::guard(fn() => $db->insertOne('customers', $doc),
 *       ['uq_tenant_code' => ['code', 'This customer code is already used.']]);
 */
final class Unique
{
    public static function guard(callable $fn, array $map): mixed
    {
        try {
            return $fn();
        } catch (DbException $e) {
            if ($e->isDuplicate() && ($f = $map[$e->index() ?? ''] ?? null)) {
                throw ValidationException::field($f[0], $f[1]);
            }
            throw $e;
        }
    }
}
