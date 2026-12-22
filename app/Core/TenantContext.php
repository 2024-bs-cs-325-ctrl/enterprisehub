<?php
declare(strict_types=1);

namespace App\Core;

use MongoDB\BSON\ObjectId;

/**
 * Who is making this request — populated ONLY by authentication middleware
 * from the server-side session. tenantId is never taken from client input;
 * every tenant-scoped query adds { tenantId: TenantContext::requireTenantId() }.
 *
 * user()/tenant() are plain arrays (ids as strings) for views and JSON;
 * tenantId()/userId() are ObjectIds for queries.
 */
final class TenantContext
{
    private static ?ObjectId $tenantId = null;
    private static ?ObjectId $userId = null;
    private static ?array $user = null;
    private static ?array $tenant = null;
    private static ?array $admin = null;
    private static array $permissions = [];      // code => true
    private static array $roles = [];            // [['id' => …, 'name' => …]]

    public static function setUser(array $user, array $tenant, array $permissions, array $roles): void
    {
        self::$user = $user;
        self::$tenant = $tenant;
        self::$tenantId = new ObjectId($tenant['id']);
        self::$userId = new ObjectId($user['id']);
        self::$permissions = array_fill_keys($permissions, true);
        self::$roles = $roles;
        self::$admin = null;
    }

    public static function setPlatformAdmin(array $admin): void
    {
        self::clear();
        self::$admin = $admin;
    }

    /** Used by CLI tools/tests and by registration (no session yet). */
    public static function forTenant(ObjectId $tenantId, ?ObjectId $userId = null): void
    {
        self::clear();
        self::$tenantId = $tenantId;
        self::$userId = $userId;
    }

    public static function clear(): void
    {
        self::$tenantId = self::$userId = null;
        self::$user = self::$tenant = self::$admin = null;
        self::$permissions = self::$roles = [];
    }

    public static function tenantId(): ?ObjectId    { return self::$tenantId; }
    public static function userId(): ?ObjectId      { return self::$userId; }
    public static function user(): ?array           { return self::$user; }
    public static function tenant(): ?array         { return self::$tenant; }
    public static function admin(): ?array          { return self::$admin; }
    public static function adminId(): ?ObjectId     { return self::$admin ? new ObjectId(self::$admin['id']) : null; }
    public static function isPlatformAdmin(): bool  { return self::$admin !== null; }
    public static function roles(): array           { return self::$roles; }
    public static function permissions(): array     { return array_keys(self::$permissions); }

    /** Tenant id or fail closed (403) — use in every tenant-scoped data access. */
    public static function requireTenantId(): ObjectId
    {
        return self::$tenantId ?? throw HttpException::forbidden('No company context.');
    }

    public static function can(string $permission): bool
    {
        return isset(self::$permissions[$permission]);
    }

    public static function canAny(string ...$permissions): bool
    {
        foreach ($permissions as $p) {
            if (isset(self::$permissions[$p])) {
                return true;
            }
        }
        return false;
    }

    public static function setting(string $key, mixed $default = null): mixed
    {
        return self::$tenant['settings'][$key] ?? $default;
    }
}
