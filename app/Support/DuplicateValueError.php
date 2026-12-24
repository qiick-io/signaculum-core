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
 *
 * Only for the tables whose forms and API calls have that `unique` rule. Naming the field of any other
 * table could reveal something: a reset token exists only for an email that has an account.
 */
final class DuplicateValueError
{
    /** The submitted fields with a unique index, as they appear in the index or its columns. */
    private const string UNIQUE_FIELDS = '/(?:^|[^a-z])(slug|email|username|name)(?:[^a-z]|$)/';

    private const string WRITE_TO_TABLE = '/^\s*(?:insert into|update)\s+["`]?([a-z_]+)["`]?\s/i';

    /** @var list<string> */
    private const array TABLES = ['organisations', 'users', 'user_groups'];

    /**
     * Two reset requests for one account at once: the first one has stored its token and sends the
     * link, so the second one is a repeated request and not a fault.
     */
    public static function isConcurrentPasswordReset(UniqueConstraintViolationException $violation): bool
    {
        return self::tableOf($violation) === config('auth.passwords.'.config('auth.defaults.passwords').'.table');
    }

    private static function tableOf(UniqueConstraintViolationException $violation): ?string
    {
        return preg_match(self::WRITE_TO_TABLE, $violation->getSql(), $matches) === 1 ? $matches[1] : null;
    }

    /** The violation itself when another table or a value the request did not send caused it. */
    public static function fromViolation(UniqueConstraintViolationException $violation, Request $request): Throwable
    {
        if (! in_array(self::tableOf($violation), self::TABLES, true)) {
            return $violation;
        }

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
