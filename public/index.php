<?php
declare(strict_types=1);

/**
 * Front controller — the only PHP file inside the web root.
 * Everything else (app code, config, SQL, storage) lives outside public/.
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\ErrorHandler;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\Session;

$request = Request::capture();

try {
    Session::start();
    $router = new Router();
    (require BASE_PATH . '/routes/web.php')($router);
    (require BASE_PATH . '/routes/api.php')($router);
    $response = $router->dispatch($request);
} catch (Throwable $e) {
    $response = ErrorHandler::toResponse($e, $request);
}

// security headers on every response
$response
    ->withHeader('X-Content-Type-Options', 'nosniff')
    ->withHeader('X-Frame-Options', 'DENY')
    ->withHeader('Referrer-Policy', 'same-origin')
    ->withHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
    ->withHeader('Content-Security-Policy',
        "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; " .
        "font-src 'self'; connect-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'self'")
    ->send();
