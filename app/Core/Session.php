<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Hardened PHP session.
 *  - strict mode (rejects uninitialised session ids → fixation protection)
 *  - cookie: HttpOnly, SameSite=Strict, Secure when on HTTPS, scoped to the app path
 *  - idle and absolute timeouts
 *  - id regenerated on login / privilege change
 */
final class Session
{
    private static bool $started = false;

    public static function start(): void
    {
        if (self::$started || PHP_SAPI === 'cli') {
            self::$started = true;
            $_SESSION ??= [];
            return;
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');

        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        session_name(Config::get('session.name'));
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => (base_path() ?: '') . '/',
            'secure'   => $https,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        session_start();
        self::$started = true;
        self::enforceTimeouts();
    }

    private static function enforceTimeouts(): void
    {
        $now = time();
        $created = $_SESSION['_created'] ?? $now;
        $last    = $_SESSION['_last_activity'] ?? $now;
        if ($now - $last > Config::get('session.idle_timeout') || $now - $created > Config::get('session.absolute_timeout')) {
            self::destroy();
            session_start();
            $_SESSION['_expired'] = true;
            $created = $now;
        }
        $_SESSION['_created'] = $created;
        $_SESSION['_last_activity'] = $now;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public static function forget(string $key): void
    {
        unset($_SESSION[$key]);
    }

    /** New session id, same data — call on login and privilege changes. */
    public static function regenerate(): void
    {
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $_SESSION['_created'] = time();
        Csrf::rotate();
    }

    public static function destroy(): void
    {
        $_SESSION = [];
        if (PHP_SAPI === 'cli' || session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'],
            'httponly' => true, 'samesite' => 'Strict',
        ]);
        session_destroy();
    }

    /** One-time message for the next page load. */
    public static function flash(string $key, ?string $value = null): ?string
    {
        if ($value !== null) {
            $_SESSION['_flash'][$key] = $value;
            return null;
        }
        $v = $_SESSION['_flash'][$key] ?? null;
        unset($_SESSION['_flash'][$key]);
        return $v;
    }
}
