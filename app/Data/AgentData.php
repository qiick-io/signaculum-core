<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\PrincipalTypeEnum;

/**
 * A validated agent or service principal to create (#317): its name, kind, organisation and the
 * optional member who owns it. The owner is a user id; CreateAgentAction resolves it to the
 * member's active `user` principal in that organisation.
 */
final readonly class AgentData
{
    public function __construct(
        public string $name,
        public PrincipalTypeEnum $type,
        public string $organisationId,
        public ?int $ownerUserId = null,
    ) {}
}
