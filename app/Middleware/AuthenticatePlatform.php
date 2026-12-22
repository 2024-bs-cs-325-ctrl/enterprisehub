<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\TenantContext;
use App\Services\AuthService;

/** Super-administrator authentication (separate identity store: platformAdmins). */
final class AuthenticatePlatform implements Middleware
{
    public function handle(Request $request, callable $next): Response
    {
        $auth = Session::get('auth');
        if (!is_array($auth) || ($auth['type'] ?? null) !== 'platform') {
            if (is_array($auth) && ($auth['type'] ?? null) === 'user') {
                throw HttpException::forbidden('This area is restricted to platform administrators.');
            }
            throw HttpException::unauthorized();
        }
        $admin = (new AuthService())->resolvePlatformAdmin((string)($auth['admin_id'] ?? ''));
        if ($admin === null) {
            Session::destroy();
            throw HttpException::unauthorized();
        }
        TenantContext::setPlatformAdmin($admin);
        return $next($request);
    }
}
