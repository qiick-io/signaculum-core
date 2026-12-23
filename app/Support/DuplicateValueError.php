<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Two requests can both pass a `unique` rule and then write the same value. The database refuses
 * the second one; this turns that refusal into the error the rule would have given, so the person
 * sees the field to change and not a server error.
 */
final class DuplicateValueError
{
    /** The submitted fields with a unique index, as they appear in the index or its columns. */
    private const string UNIQUE_FIELDS = '/(?:^|[^a-z])(slug|email|username|name)(?:[^a-z]|$)/';

    /** The violation itself when the request did not send the value: that is a fault of the server. */
    public static function fromViolation(UniqueConstraintViolationException $violation, Request $request): Throwable
    {
        // PostgreSQL and SQLite name the columns, MySQL and MariaDB only the index.
        $source = implode(' ', $violation->columns !== [] ? $violation->columns : [(string) $violation->index]);

        if (preg_match(self::UNIQUE_FIELDS, $source, $matches) !== 1 || ! $request->filled($matches[1])) {
            return $violation;
        }

        return ValidationException::withMessages([
            $matches[1] => __('validation.unique', ['attribute' => $matches[1]]),
        ]);
    }
}
