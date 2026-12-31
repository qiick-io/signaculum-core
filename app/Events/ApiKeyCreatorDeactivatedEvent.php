<?php

declare(strict_types=1);

namespace App\Events;

use App\Actions\DeactivateUserAction;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Domain event: deactivating an account revoked the Admin API keys it created that still worked
 * ({@see DeactivateUserAction}, rule api-auth/deactivated-person-keys). Raised whether or not the
 * user was still an instance admin, so the remaining admins always hear about it.
 */
final readonly class ApiKeyCreatorDeactivatedEvent implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  list<string>  $revokedApiKeyPublicIds
     */
    public function __construct(
        public string $creatorSubject,
        public array $revokedApiKeyPublicIds,
    ) {}
}
