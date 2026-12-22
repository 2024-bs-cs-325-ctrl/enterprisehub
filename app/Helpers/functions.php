<?php
declare(strict_types=1);

use App\Core\Config;
use App\Core\Csrf;
use App\Core\Request;

/** HTML-escape for output (XSS protection). */
function e(mixed $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Base path the app is served under, e.g. "/enterprisehub". */
function base_path(): string
{
    static $base = null;
    if ($base === null) {
        $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
        $base = rtrim(str_replace('\\', '/', dirname($script)), '/');      // dirname('/x.php') is '\' on Windows
        if ($base === '.' || $base === '/') {
            $base = '';
        }
    }
    return $base;
}

/** Absolute-path URL inside the app. */
function url(string $path = '/'): string
{
    return base_path() . '/' . ltrim($path, '/');
}

function asset(string $path): string
{
    $file = BASE_PATH . '/public/assets/' . ltrim($path, '/');
    $v = is_file($file) ? filemtime($file) : 0;   // cache-busting
    return url('assets/' . ltrim($path, '/')) . '?v=' . $v;
}

function config(string $key, mixed $default = null): mixed
{
    return Config::get($key, $default);
}

function csrf_token(): string
{
    return Csrf::token();
}

function money(float|string|null $amount, ?string $currency = null): string
{
    $s = number_format((float)$amount, 2);
    return $currency ? "$currency $s" : $s;
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

function client_ip(): string
{
    return Request::capture()->ip();
}
