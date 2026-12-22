<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Core\Request;
use App\Core\Response;
use App\Core\Session;

/** Signed-in visitors opening login/register pages are sent to their dashboard. */
final class RedirectIfAuthenticated implements Middleware
{
    public function handle(Request $request, callable $next): Response
    {
        $type = Session::get('auth')['type'] ?? null;
        if (!$request->isApi() && $type === 'user') {
            return Response::redirect('/dashboard');
        }
        if (!$request->isApi() && $type === 'platform') {
            return Response::redirect('/platform');
        }
        return $next($request);
    }
}
