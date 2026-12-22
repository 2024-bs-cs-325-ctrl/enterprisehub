<?php
declare(strict_types=1);

namespace App\Core;

use MongoDB\Driver\Exception\BulkWriteException;
use MongoDB\Driver\Exception\CommandException;
use RuntimeException;
use Throwable;

/**
 * A MongoDB server/driver error with its server error code.
 *   11000  duplicate key (unique index)            → isDuplicate(), index()
 *   121    document failed validation ($jsonSchema) → isValidation()
 *   112    write conflict (concurrent transaction)
 */
final class DbException extends RuntimeException
{
    public const DUPLICATE_KEY = 11000;
    public const VALIDATION = 121;
    public const WRITE_CONFLICT = 112;

    public static function from(Throwable $e): self
    {
        $code = 0;
        $message = $e->getMessage();
        if ($e instanceof BulkWriteException) {
            $errors = $e->getWriteResult()->getWriteErrors();
            if ($errors) {
                $code = $errors[0]->getCode();
                $message = $errors[0]->getMessage();
            } elseif ($wce = $e->getWriteResult()->getWriteConcernError()) {
                $code = $wce->getCode();
                $message = $wce->getMessage();
            }
        } elseif ($e instanceof CommandException) {
            $code = (int)$e->getCode();
        } else {
            $code = (int)$e->getCode();
        }
        return new self($message, $code, $e);
    }

    public function isDuplicate(): bool  { return $this->code === self::DUPLICATE_KEY; }
    public function isValidation(): bool { return $this->code === self::VALIDATION; }

    /** Name of the unique index that was violated (from the E11000 message). */
    public function index(): ?string
    {
        return preg_match('/index: (\S+)/', $this->getMessage(), $m) ? $m[1] : null;
    }

    public function hasErrorLabel(string $label): bool
    {
        $p = $this->getPrevious();
        return $p !== null && method_exists($p, 'hasErrorLabel') && $p->hasErrorLabel($label);
    }
}
