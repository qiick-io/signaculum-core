<?php

declare(strict_types=1);

namespace App\Services;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Reads submitted record ids, so the access check, identity confirmation and the write all
 * see the same ids. Laravel's `integer` rule is looser: it accepts `true`, whole floats and
 * padded strings, which a later `intval()` turns into a different record.
 */
final class RecordIdParserService
{
    /** A positive PHP int, or a canonical digit string as a browser form sends it. */
    public static function parse(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (! is_string($value) || preg_match('/\A[1-9][0-9]*\z/', $value) !== 1) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT);

        return is_int($id) ? $id : null;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<int>|null null when any entry is not a record id
     */
    public static function parseList(array $values): ?array
    {
        $ids = [];

        foreach ($values as $value) {
            $id = self::parse($value);

            if ($id === null) {
                return null;
            }

            $ids[] = $id;
        }

        return $ids;
    }

    /** The validation rule for one submitted record id. */
    public static function rule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (self::parse($value) === null) {
                $fail('validation.integer')->translate();
            }
        };
    }

    /**
     * The validation rule for a submitted id list: absent, null or an array. Implicit, because
     * Laravel skips ordinary rules for a whitespace-only string and would accept it as empty.
     */
    public static function listRule(): ValidationRule
    {
        return new class implements ValidationRule
        {
            public bool $implicit = true;

            public function validate(string $attribute, mixed $value, Closure $fail): void
            {
                if ($value !== null && ! is_array($value)) {
                    $fail('validation.array')->translate();
                }
            }
        };
    }
}
