<?php

declare(strict_types=1);

namespace App\Support;

use PDOException;
use Qiick\Audit\Exceptions\AuditWriteException;
use Throwable;

/** Database exception messages and their previous exceptions can contain SQL and personal data. */
final class DatabaseFailureLogService
{
    /** @return array{exception_class: class-string<PDOException|AuditWriteException>, exception_code: string}|null */
    public static function context(?Throwable $exception): ?array
    {
        while ($exception !== null) {
            if ($exception instanceof PDOException || $exception instanceof AuditWriteException) {
                // The audit package discards the original exception but keeps its diagnostic codes.
                $codes = $exception instanceof AuditWriteException ? $exception->context() : [];
                $code = (string) ($codes['sql_state'] ?? $codes['driver_error_code'] ?? $exception->getCode());

                return [
                    'exception_class' => $exception::class,
                    'exception_code' => preg_match('/\A(?:[A-Z0-9]{5}|[0-9]{1,10})\z/', $code) === 1 ? $code : 'unknown',
                ];
            }

            $exception = $exception->getPrevious();
        }

        return null;
    }
}
