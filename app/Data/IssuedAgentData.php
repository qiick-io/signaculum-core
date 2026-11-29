<?php

declare(strict_types=1);

namespace App\Data;

use App\Models\Client;
use App\Models\Principal;

/**
 * A newly created agent with its client_credentials client. `plainTextSecret` exists only here:
 * the database keeps the hash, so the UI shows it once.
 */
final readonly class IssuedAgentData
{
    public function __construct(
        public Principal $principal,
        public Client $client,
        public string $plainTextSecret,
    ) {}
}
