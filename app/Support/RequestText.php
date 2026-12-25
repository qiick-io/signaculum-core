<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

/** Reads a request parameter that should be text. */
final class RequestText
{
    /** Empty for anything else: PHP cannot turn the array of `?sort[]=x` into text, which would be a server error. */
    public static function from(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? $value : '';
    }
}
