<?php

declare(strict_types=1);

namespace App\Data;

/**
 * Query parameters shared by the admin applications list and API.
 */
final readonly class ApplicationFilterData
{
    public const array REGISTRATION_ORIGIN_RULES = ['nullable', 'string', 'regex:/\A[0-9a-f]{64}\z/'];

    public function __construct(
        public string $search,
        public string $sort,
        public string $direction,
        public int $perPage,
        public ?string $registrationOrigin,
    ) {}
}
