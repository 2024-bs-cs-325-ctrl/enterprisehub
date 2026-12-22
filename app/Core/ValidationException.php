<?php
declare(strict_types=1);

namespace App\Core;

/** 422 with per-field messages: ['email' => ['The email field is required.']] */
final class ValidationException extends HttpException
{
    public function __construct(array $errors, string $message = 'Please correct the highlighted fields.')
    {
        parent::__construct(422, $message, $errors);
    }

    public static function field(string $field, string $message): self
    {
        return new self([$field => [$message]], $message);
    }
}
