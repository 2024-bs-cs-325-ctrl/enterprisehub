<?php
declare(strict_types=1);

namespace App\Middleware;

/**
 * Maps route middleware aliases to classes.
 *   'auth'              → tenant user must be signed in (company must be active)
 *   'platform'          → super administrator must be signed in
 *   'guest'             → only for signed-out visitors (login/register pages)
 *   'csrf'              → verify CSRF token on state-changing requests
 *   'perm:a.b[,c.d]'    → user must hold at least one of the listed permissions
 */
final class Registry
{
    public static function resolve(string $alias): Middleware
    {
        [$name, $arg] = array_pad(explode(':', $alias, 2), 2, null);
        return match ($name) {
            'auth'     => new Authenticate(),
            'platform' => new AuthenticatePlatform(),
            'guest'    => new RedirectIfAuthenticated(),
            'csrf'     => new VerifyCsrf(),
            'perm'     => new RequirePermission(explode(',', (string)$arg)),
            default    => throw new \LogicException("Unknown middleware: $alias"),
        };
    }
}
