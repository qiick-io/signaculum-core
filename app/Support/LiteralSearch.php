<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/** Finds rows where one of the columns contains the search, in any letter case. */
final class LiteralSearch
{
    /**
     * The search is plain text: `%` and `_` are no wildcards, so `john_smith` does not match `john.smith`.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  non-empty-list<literal-string>  $columns
     */
    public static function apply(Builder $query, array $columns, string $search): void
    {
        if ($search === '') {
            return;
        }

        $term = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

        $query->where(function (Builder $matches) use ($columns, $term): void {
            foreach ($columns as $column) {
                $matches->orWhereRaw("lower({$column}) LIKE lower(?) ESCAPE '!'", [$term]);
            }
        });
    }
}
