<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\TenantContext;
use App\Services\AuthService;

/**
 * Tenant-user authentication + tenant context.
 * Re-validates on EVERY request that the user is still active and that the
 * company is still active (a suspension takes effect immediately), and reloads
 * permissions (a revoked permission takes effect immediately).
 */
final class Authenticate implements Middleware
{
    public function handle(Request $request, callable $next): Response
    {
        $auth = Session::get('auth');
        if (!is_array($auth) || ($auth['type'] ?? null) !== 'user') {
            throw HttpException::unauthorized(Session::get('_expired') ? 'Your session expired. Please sign in again.' : 'Please sign in to continue.');
        }

        $ctx = (new AuthService())->resolveUser((string)($auth['user_id'] ?? ''), (string)($auth['tenant_id'] ?? ''));
        if ($ctx === null) {
            Session::destroy();
            throw HttpException::unauthorized('Your account or company is no longer active.');
        }

        TenantContext::setUser($ctx['user'], $ctx['tenant'], $ctx['permissions'], $ctx['roles']);
        return $next($request);
    }
}
