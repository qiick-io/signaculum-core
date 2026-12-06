<?php

declare(strict_types=1);

namespace App\Data;

use SensitiveParameter;

/** Validated account and organisation details for the first owner. */
final readonly class FirstOwnerData
{
    public function __construct(
        public OrganisationData $organisation,
        public string $firstName,
        public ?string $lastName,
        public string $email,
        #[SensitiveParameter] public string $password,
    ) {}
}
