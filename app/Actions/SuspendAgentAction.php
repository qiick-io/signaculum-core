<?php

declare(strict_types=1);

namespace App\Actions;

use App\Listeners\RevokeDeactivatedPrincipalClientsListener;
use App\Models\Principal;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Enums\DeactivationReasonEnum;

/**
 * Suspends an agent or service principal (#317) as `admin` through qiick/laravel-access'
 * {@see PrincipalDirectoryContract::deactivate()}: the principals it owns follow, and after commit
 * {@see RevokeDeactivatedPrincipalClientsListener} revokes their clients and access
 * tokens, and RevokeDeactivatedPrincipalApiKeysListener their API keys. Final: the package never
 * reactivates a service principal; create a new agent instead. Idempotent.
 */
final class SuspendAgentAction
{
    public function __construct(
        private readonly PrincipalDirectoryContract $principalDirectory,
    ) {}

    public function execute(Principal $principal): void
    {
        $this->principalDirectory->deactivate($principal, DeactivationReasonEnum::Admin);
    }
}
