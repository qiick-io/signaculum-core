<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Query\Builder;

/** Counts one extra result to distinguish an exact total from a lower bound. */
final class BoundedCountService
{
    private const int LIMIT = 1000;

    /**
     * The caller projects one row per item, including distinct IDs when necessary.
     *
     * @return array{total: int, is_total_capped: bool}
     */
    public static function forQuery(Builder $query): array
    {
        $bounded = (clone $query)->limit(self::LIMIT + 1);
        $total = $query->newQuery()->fromSub($bounded, 'bounded_count')->count();

        return [
            'total' => min($total, self::LIMIT),
            'is_total_capped' => $total > self::LIMIT,
        ];
    }
}
