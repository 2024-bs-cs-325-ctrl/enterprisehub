<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Small router with route groups and a middleware pipeline.
 *
 *   $r->group(['prefix' => '/api', 'middleware' => ['auth', 'csrf']], function (Router $r) {
 *       $r->get('/customers/{id}', [CustomerController::class, 'show'], ['perm:sales.view']);
 *   });
 *
 * Middleware aliases are resolved in Middleware\Registry.
 */
final class Router
{
    private array $routes = [];
    private array $groupStack = [];

    public function get(string $path, array|\Closure $handler, array $mw = []): void    { $this->add('GET', $path, $handler, $mw); }
    public function post(string $path, array|\Closure $handler, array $mw = []): void   { $this->add('POST', $path, $handler, $mw); }
    public function put(string $path, array|\Closure $handler, array $mw = []): void    { $this->add('PUT', $path, $handler, $mw); }
    public function delete(string $path, array|\Closure $handler, array $mw = []): void { $this->add('DELETE', $path, $handler, $mw); }

    public function group(array $attrs, callable $routes): void
    {
        $this->groupStack[] = $attrs;
        $routes($this);
        array_pop($this->groupStack);
    }

    private function add(string $method, string $path, array|\Closure $handler, array $mw): void
    {
        $prefix = '';
        $middleware = [];
        foreach ($this->groupStack as $g) {
            $prefix .= $g['prefix'] ?? '';
            $middleware = array_merge($middleware, $g['middleware'] ?? []);
        }
        $full = '/' . trim($prefix . '/' . trim($path, '/'), '/');
        $regex = '#^' . preg_replace('#\{([a-z_]+)\}#', '(?P<$1>[A-Za-z0-9_-]{1,64})', $full) . '$#';
        $this->routes[] = [$method, $regex, $handler, array_merge($middleware, $mw)];
    }

    public function dispatch(Request $request): Response
    {
        $allowed = [];
        foreach ($this->routes as [$method, $regex, $handler, $middleware]) {
            if (!preg_match($regex, $request->path(), $m)) {
                continue;
            }
            if ($method !== $request->method() && !($method === 'GET' && $request->method() === 'HEAD')) {
                $allowed[] = $method;
                continue;
            }
            $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            $request->setParams($params);

            $core = function (Request $req) use ($handler, $params): Response {
                if ($handler instanceof \Closure) {
                    return $handler($req, ...array_values($params));
                }
                [$class, $action] = $handler;
                return (new $class())->$action($req, ...array_map('intval', array_values($params)));
            };
            return $this->pipeline($middleware, $core)($request);
        }
        if ($allowed) {
            throw new HttpException(405, 'Method not allowed.');
        }
        throw HttpException::notFound('Page');
    }

    private function pipeline(array $middleware, callable $core): callable
    {
        $next = $core;
        foreach (array_reverse($middleware) as $alias) {
            $instance = \App\Middleware\Registry::resolve($alias);
            $next = fn(Request $r) => $instance->handle($r, $next);
        }
        return $next;
    }
}
