<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Support\RequestText;
use Illuminate\Http\Request;

/**
 * Shared search query string for admin list controllers (`search` query param).
 */
trait ValidatesSearchQueryTrait
{
    public const SEARCH_MAX_LENGTH = 255;

    /**
     * Trimmed search string, cut at the length ceiling: ignoring a longer one would list everything.
     */
    protected function validatedSearch(Request $request, string $key = 'search'): string
    {
        return mb_substr(trim(RequestText::from($request, $key)), 0, self::SEARCH_MAX_LENGTH);
    }
}
