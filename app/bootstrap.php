<?php
declare(strict_types=1);

/**
 * Application bootstrap: paths, autoloader, configuration, error handling.
 * Included by public/index.php and by CLI tools/tests.
 */

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', __DIR__);
define('STORAGE_PATH', BASE_PATH . '/storage');

// PSR-4 autoloader: App\Foo\Bar → app/Foo/Bar.php
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'App\\')) {
        return;
    }
    $file = APP_PATH . '/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require APP_PATH . '/Helpers/functions.php';

App\Core\Config::load(require APP_PATH . '/Config/config.php');

date_default_timezone_set(App\Core\Config::get('app.timezone'));
mb_internal_encoding('UTF-8');

foreach (['logs', 'mail', 'backups', 'exports'] as $dir) {
    if (!is_dir(STORAGE_PATH . "/$dir")) {
        mkdir(STORAGE_PATH . "/$dir", 0750, true);
    }
}

error_reporting(E_ALL);
ini_set('display_errors', '0');          // never leak errors to clients
ini_set('log_errors', '1');
ini_set('error_log', STORAGE_PATH . '/logs/php-error.log');

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});
