<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;

/**
 * Laravel's empty-string conversion, except for the id-list roots of the group forms: there
 * null means "clear the list", so an empty string must reach validation as sent and get a
 * field error. An explicit empty array still clears.
 */
final class ConvertEmptyStringsToNullMiddleware extends ConvertEmptyStringsToNull
{
    private const array KEPT_KEYS = ['user_ids', 'role_ids'];

    /**
     * @param  string  $key
     * @param  mixed  $value
     * @return mixed
     */
    protected function transform($key, $value)
    {
        return in_array($key, self::KEPT_KEYS, true) ? $value : parent::transform($key, $value);
    }
}
