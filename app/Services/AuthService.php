<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Session;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;

/**
 * Authentication for tenant users and platform administrators.
 *  - password_hash()/password_verify() with transparent re-hashing
 *  - generic failure message + dummy hash check (no user enumeration by timing)
 *  - throttling from loginAttempts (per account and per IP); a TTL index
 *    deletes attempts after the lock-out window, so no clean-up job is needed
 *  - session id regenerated on login (fixation protection)
 */
final class AuthService
{
    private const PLATFORM_SLUG = '__platform__';

    private Database $db;

    public function __construct()
    {
        $this->db = Database::instance();
    }

    // ------------------------------------------------------------------ login

    /** @return string redirect path after successful login */
    public function login(string $slug, string $email, string $password, Request $req): string
    {
        $slug = mb_strtolower(trim($slug));
        $email = mb_strtolower(trim($email));
        $this->throttle($slug, $email, $req->ip());

        $tenant = $this->db->findOne('tenants', ['slug' => $slug], ['projection' => ['name' => 1, 'status' => 1, 'statusReason' => 1]]);
        $user = $tenant ? $this->db->findOne('users', ['tenantId' => $tenant['_id'], 'email' => $email],
            ['projection' => ['name' => 1, 'passwordHash' => 1, 'status' => 1]]) : null;

        if (!password_verify($password, $user['passwordHash'] ?? self::dummyHash())) {
            $this->recordAttempt($slug, $email, $req->ip(), false);
            if ($tenant) {
                ActivityLogger::write($tenant['_id'], 'system', null, 'auth.failed', "Failed sign-in for $email");
            }
            throw HttpException::unauthorized('Invalid company code, e-mail or password.');
        }

        // correct credentials — now the account/company state may be revealed
        if ($user['status'] !== 'active') {
            throw HttpException::forbidden('Your user account has been deactivated. Contact your company administrator.');
        }
        match ($tenant['status']) {
            'active'    => null,
            'pending'   => throw HttpException::forbidden('Your company registration is awaiting approval by the platform administrator.'),
            'suspended' => throw HttpException::forbidden('Your company account is suspended' . (!empty($tenant['statusReason']) ? ': ' . $tenant['statusReason'] : '.')),
            default     => throw HttpException::forbidden('Your company registration was not approved.'),
        };

        $set = ['lastLoginAt' => Database::now()];
        if (password_needs_rehash($user['passwordHash'], PASSWORD_DEFAULT)) {
            $set['passwordHash'] = password_hash($password, PASSWORD_DEFAULT);
        }
        $this->db->updateOne('users', ['_id' => $user['_id'], 'tenantId' => $tenant['_id']], ['$set' => $set]);
        $this->recordAttempt($slug, $email, $req->ip(), true);

        Session::regenerate();
        Session::set('auth', ['type' => 'user', 'user_id' => (string)$user['_id'], 'tenant_id' => (string)$tenant['_id']]);
        Session::forget('_expired');

        ActivityLogger::write($tenant['_id'], 'user', $user['_id'], 'auth.login', "{$user['name']} signed in", null, null, $user['name']);
        return '/dashboard';
    }

    public function loginPlatform(string $email, string $password, Request $req): string
    {
        $email = mb_strtolower(trim($email));
        $this->throttle(self::PLATFORM_SLUG, $email, $req->ip());

        $admin = $this->db->findOne('platformAdmins', ['email' => $email]);
        if (!password_verify($password, $admin['passwordHash'] ?? self::dummyHash()) || !($admin['isActive'] ?? false)) {
            $this->recordAttempt(self::PLATFORM_SLUG, $email, $req->ip(), false);
            ActivityLogger::write(null, 'system', null, 'platform.auth.failed', "Failed platform sign-in for $email");
            throw HttpException::unauthorized('Invalid e-mail or password.');
        }
        $set = ['lastLoginAt' => Database::now()];
        if (password_needs_rehash($admin['passwordHash'], PASSWORD_DEFAULT)) {
            $set['passwordHash'] = password_hash($password, PASSWORD_DEFAULT);
        }
        $this->db->updateOne('platformAdmins', ['_id' => $admin['_id']], ['$set' => $set]);
        $this->recordAttempt(self::PLATFORM_SLUG, $email, $req->ip(), true);

        Session::regenerate();
        Session::set('auth', ['type' => 'platform', 'admin_id' => (string)$admin['_id']]);
        Session::forget('_expired');

        ActivityLogger::write(null, 'platform_admin', $admin['_id'], 'platform.auth.login', "{$admin['name']} signed in", null, null, $admin['name']);
        return '/platform';
    }

    public function logout(): void
    {
        ActivityLogger::log('auth.logout', 'Signed out');
        Session::destroy();
    }

    // ------------------------------------------------- per-request resolution

    /**
     * Loads user, company (settings + plan snapshot), roles and permissions.
     * Returns null when the user or the company is no longer active, so a
     * suspension or deactivation takes effect on the very next request.
     */
    public function resolveUser(string $userId, string $tenantId): ?array
    {
        $uid = Database::id($userId);
        $tid = Database::id($tenantId);
        if (!$uid || !$tid) {
            return null;
        }
        $user = $this->db->findOne('users', ['_id' => $uid, 'tenantId' => $tid], ['projection' => ['passwordHash' => 0]]);
        $tenant = $user ? $this->db->findById('tenants', $tid) : null;
        if (!$user || $user['status'] !== 'active' || ($tenant['status'] ?? null) !== 'active') {
            return null;
        }

        // roles are referenced (N:M); each role embeds its permission codes
        $roles = $this->db->find('roles', ['tenantId' => $tid, '_id' => ['$in' => $user['roleIds'] ?? []]],
            ['projection' => ['name' => 1, 'permissions' => 1], 'sort' => ['name' => 1]]);
        $permissions = array_values(array_unique(array_merge([], ...array_map(fn($r) => $r['permissions'], $roles))));

        $plainTenant = Database::plain($tenant);
        $plainTenant['plan'] = [
            'code' => $plainTenant['subscription']['planCode'], 'name' => $plainTenant['subscription']['planName'] ?? $plainTenant['subscription']['planCode'],
            'max_users' => $plainTenant['subscription']['limits']['users'] ?? 0,
            'max_employees' => $plainTenant['subscription']['limits']['employees'] ?? 0,
            'max_warehouses' => $plainTenant['subscription']['limits']['warehouses'] ?? 0,
            'start_date' => substr((string)$plainTenant['subscription']['startDate'], 0, 10),
        ];
        return [
            'user'        => Database::plain($user),
            'tenant'      => $plainTenant,
            'roles'       => array_map(fn($r) => ['id' => (string)$r['_id'], 'name' => $r['name']], $roles),
            'permissions' => $permissions,
        ];
    }

    public function resolvePlatformAdmin(string $adminId): ?array
    {
        $id = Database::id($adminId);
        $a = $id ? $this->db->findById('platformAdmins', $id, [], ['projection' => ['passwordHash' => 0]]) : null;
        return ($a && $a['isActive']) ? Database::plain($a) : null;
    }

    // --------------------------------------------------------------- helpers

    private function throttle(string $slug, string $email, string $ip): void
    {
        $window = (int)Config::get('security.login_window_minutes');
        $since = new UTCDateTime((time() - $window * 60) * 1000);
        $byAccount = $this->db->count('loginAttempts', ['email' => $email, 'tenantSlug' => $slug, 'success' => false, 'attemptedAt' => ['$gt' => $since]]);
        $byIp = $this->db->count('loginAttempts', ['ip' => $ip, 'success' => false, 'attemptedAt' => ['$gt' => $since]]);
        if ($byAccount >= (int)Config::get('security.login_max_attempts') || $byIp >= (int)Config::get('security.ip_max_attempts')) {
            throw new HttpException(429, "Too many failed sign-in attempts. Please try again in $window minutes.");
        }
    }

    private function recordAttempt(string $slug, string $email, string $ip, bool $success): void
    {
        $this->db->insertOne('loginAttempts', [
            'tenantSlug' => mb_substr($slug, 0, 60), 'email' => mb_substr($email, 0, 150),
            'ip' => mb_substr($ip, 0, 45), 'success' => $success, 'attemptedAt' => Database::now(),
        ]);
        if ($success) {   // a successful login clears the account's failure streak
            $this->db->deleteMany('loginAttempts', ['email' => $email, 'tenantSlug' => $slug, 'success' => false]);
        }
    }

    /** Verifying against a dummy hash keeps response time equal for unknown accounts. */
    private static function dummyHash(): string
    {
        static $hash = null;
        return $hash ??= password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
    }
}
