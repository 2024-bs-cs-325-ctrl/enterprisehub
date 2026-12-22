<?php
/**
 * Router for PHP's built-in web server (development/testing without Apache):
 *
 *   php -S 127.0.0.1:8090 -t public dev/router.php
 *
 * Static files under public/ are served directly; everything else goes to the
 * front controller, exactly like public/.htaccess does under Apache.
 */
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$public = realpath(__DIR__ . '/../public');
$file = realpath($public . $path);
if ($path !== '/' && $file !== false && str_starts_with($file, $public) && is_file($file) && !str_ends_with($file, '.php')) {
    return false;
}
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $public . DIRECTORY_SEPARATOR . 'index.php';
require $public . '/index.php';
