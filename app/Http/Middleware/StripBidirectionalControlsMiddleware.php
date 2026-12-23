<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\TransformsRequest;
use Illuminate\Support\Str;

/**
 * Removes the Unicode controls that change the reading direction (overrides, embeddings and
 * isolates) from submitted names. With one of them, a name can be shown reversed in lists and
 * mails and pass for another. Right-to-left scripts do not need them.
 *
 * Only names: secrets and tokens must arrive as they were typed. Dynamic client registration refuses
 * these characters in `client_name` by itself.
 */
final class StripBidirectionalControlsMiddleware extends TransformsRequest
{
    /** @var list<string> */
    private const array NAME_FIELDS = ['name', 'first_name', 'last_name', 'app_name'];

    protected function transform($key, $value)
    {
        if (! is_string($value) || ! in_array(Str::afterLast($key, '.'), self::NAME_FIELDS, true)) {
            return $value;
        }

        // Invalid UTF-8 gives null: leave it to the validation rules.
        return preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $value) ?? $value;
    }
}
