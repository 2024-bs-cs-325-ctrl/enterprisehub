<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Core\Csrf;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;

/** Rejects state-changing requests that do not carry the session's CSRF token. */
final class VerifyCsrf implements Middleware
{
    public function handle(Request $request, callable $next): Response
    {
        if (!$request->isReadOnly()) {
            $token = $request->header('X-CSRF-Token') ?? ($request->body()['_csrf'] ?? null);
            if (!Csrf::verify(is_string($token) ? $token : null)) {
                throw new HttpException(403, 'Your security token is invalid or expired. Please refresh the page and try again.');
            }
        }
        return $next($request);
    }
}
