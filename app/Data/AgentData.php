<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\PrincipalTypeEnum;

/**
 * A validated agent or service principal to create (#317): its name, kind, organisation and the
 * optional owner's email. CreateAgentAction resolves the email within the organisation.
 */
final readonly class AgentData
{
    public function __construct(
        public string $name,
        public PrincipalTypeEnum $type,
        public string $organisationId,
        public ?string $ownerEmail = null,
    ) {}
}
