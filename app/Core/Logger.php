<?php
declare(strict_types=1);

namespace App\Core;

/** Server-side log files in storage/logs (never shown to clients). */
final class Logger
{
    public static function error(string $message, array $context = []): void { self::write('ERROR', $message, $context); }
    public static function warning(string $message, array $context = []): void { self::write('WARNING', $message, $context); }
    public static function info(string $message, array $context = []): void { self::write('INFO', $message, $context); }

    private static function write(string $level, string $message, array $context): void
    {
        $line = sprintf("[%s] %s: %s %s\n", date('Y-m-d H:i:s'), $level, $message,
            $context ? json_encode($context, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) : '');
        @file_put_contents(STORAGE_PATH . '/logs/app-' . date('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX);
    }
}
