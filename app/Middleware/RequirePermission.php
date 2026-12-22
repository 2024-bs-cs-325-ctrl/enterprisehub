<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\TenantContext;
use App\Services\ActivityLogger;

/** RBAC gate: the user needs at least one of the listed permission codes. */
final class RequirePermission implements Middleware
{
    public function __construct(private readonly array $permissions) {}

    public function handle(Request $request, callable $next): Response
    {
        if (!TenantContext::canAny(...$this->permissions)) {
            ActivityLogger::log('access.denied',
                sprintf('Denied %s %s (needs %s)', $request->method(), $request->path(), implode(' or ', $this->permissions)));
            throw HttpException::forbidden();
        }
        return $next($request);
    }
}
