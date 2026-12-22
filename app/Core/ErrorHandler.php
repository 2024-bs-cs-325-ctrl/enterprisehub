<?php
declare(strict_types=1);

namespace App\Core;

use Throwable;

/**
 * Converts any exception into a safe response. Clients get a generic message;
 * details (SQL, stack trace) go only to storage/logs.
 */
final class ErrorHandler
{
    public static function toResponse(Throwable $e, Request $request): Response
    {
        [$status, $message, $errors] = self::classify($e);

        if ($status >= 500) {
            Logger::error(get_class($e) . ': ' . $e->getMessage(), [
                'path' => $request->method() . ' ' . $request->path(),
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
        }

        if ($request->isApi()) {
            return Response::error($message, $status, $errors);
        }
        if ($status === 401) {
            return Response::redirect(TenantContext::isPlatformAdmin() || str_starts_with($request->path(), '/platform') ? '/platform/login' : '/login');
        }
        $view = in_array($status, [403, 404], true) ? "errors/$status" : 'errors/500';
        try {
            return View::page($view, ['message' => $message, 'status' => $status], 'error', $status);
        } catch (Throwable) {
            return Response::html('<h1>' . e($status) . '</h1><p>' . e($message) . '</p>', $status);
        }
    }

    /** @return array{int,string,?array} */
    private static function classify(Throwable $e): array
    {
        if ($e instanceof HttpException) {
            return [$e->status, $e->getMessage(), $e->errors];
        }
        if ($e instanceof DbException) {
            if ($e->isDuplicate()) {          // unique index (E11000)
                return [409, 'A record with the same unique value already exists.', null];
            }
            if ($e->isValidation()) {         // $jsonSchema / $expr validator rejected the document
                Logger::warning('Document failed validation: ' . $e->getMessage());
                return [422, 'The data violates a business rule enforced by the database.', null];
            }
            if ($e->getCode() === DbException::WRITE_CONFLICT || $e->hasErrorLabel('TransientTransactionError')) {
                return [409, 'The record was changed by someone else at the same time. Please try again.', null];
            }
            if ($e->getPrevious() instanceof \MongoDB\Driver\Exception\ConnectionException) {
                return [503, 'The database is temporarily unavailable. Please try again.', null];
            }
        }
        return [500, 'An unexpected error occurred. Please try again.', null];
    }
}
