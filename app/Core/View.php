<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Minimal PHP template renderer. Views only present data; they never query the
 * database. All dynamic output must go through e().
 */
final class View
{
    public static function render(string $view, array $data = [], ?string $layout = 'app'): string
    {
        $content = self::capture($view, $data);
        if ($layout === null) {
            return $content;
        }
        return self::capture("layouts/$layout", $data + ['content' => $content]);
    }

    public static function partial(string $view, array $data = []): string
    {
        return self::capture("partials/$view", $data);
    }

    private static function capture(string $view, array $data): string
    {
        if (!preg_match('#^[a-z0-9_/-]+$#', $view)) {
            throw new \InvalidArgumentException("Invalid view name: $view");
        }
        $file = APP_PATH . "/Views/$view.php";
        if (!is_file($file)) {
            throw new \RuntimeException("View not found: $view");
        }
        extract($data, EXTR_SKIP);
        ob_start();
        try {
            require $file;
            return (string)ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
    }

    public static function page(string $view, array $data = [], ?string $layout = 'app', int $status = 200): Response
    {
        return Response::html(self::render($view, $data, $layout), $status);
    }
}
