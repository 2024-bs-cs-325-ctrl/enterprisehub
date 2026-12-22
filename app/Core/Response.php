<?php
declare(strict_types=1);

namespace App\Core;

/**
 * HTTP response. API responses use one envelope:
 *   { "success": bool, "message": string|null, "data": mixed, "errors": object|null, "meta": object|null }
 */
final class Response
{
    public function __construct(
        private string $body = '',
        private int $status = 200,
        private array $headers = [],
    ) {}

    public static function json(mixed $data = null, ?string $message = null, int $status = 200, ?array $meta = null): self
    {
        return self::envelope(true, $message, $data, null, $meta, $status);
    }

    public static function error(string $message, int $status = 400, ?array $errors = null): self
    {
        return self::envelope(false, $message, null, $errors, null, $status);
    }

    private static function envelope(bool $ok, ?string $message, mixed $data, ?array $errors, ?array $meta, int $status): self
    {
        $payload = ['success' => $ok, 'message' => $message, 'data' => $data];
        if ($errors !== null) { $payload['errors'] = $errors; }
        if ($meta !== null)   { $payload['meta'] = $meta; }
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        return new self($json, $status, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($html, $status, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public static function redirect(string $path, int $status = 302): self
    {
        $location = preg_match('#^https?://#', $path) ? $path : url($path);
        return new self('', $status, ['Location' => $location]);
    }

    public static function file(string $content, string $contentType, string $filename, bool $inline = false): self
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename);
        return new self($content, 200, [
            'Content-Type'        => $contentType,
            'Content-Disposition' => ($inline ? 'inline' : 'attachment') . '; filename="' . $safe . '"',
            'Cache-Control'       => 'no-store',
        ]);
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    public function status(): int { return $this->status; }
    public function body(): string { return $this->body; }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $k => $v) {
            header("$k: $v");
        }
        echo $this->body;
    }
}
