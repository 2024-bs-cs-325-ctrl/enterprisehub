<?php
declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/** An error that maps directly to an HTTP status and a safe client message. */
class HttpException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly ?array $errors = null,
    ) {
        parent::__construct($message, $status);
    }

    public static function notFound(string $what = 'Resource'): self      { return new self(404, "$what not found."); }
    public static function forbidden(string $msg = 'You do not have permission to perform this action.'): self { return new self(403, $msg); }
    public static function unauthorized(string $msg = 'Please sign in to continue.'): self { return new self(401, $msg); }
    public static function conflict(string $msg): self                    { return new self(409, $msg); }
    public static function badRequest(string $msg): self                  { return new self(400, $msg); }
}
