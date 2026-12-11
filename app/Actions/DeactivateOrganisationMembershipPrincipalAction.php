<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PrincipalTypeEnum;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\User;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Enums\DeactivationReasonEnum;

/**
 * Deactivates the human principal as `offboarded` when a user leaves an organisation, through
 * qiick/laravel-access' {@see PrincipalDirectoryContract::deactivate()}: the row stays for audit, the
 * principals it owns are deactivated too, and `PrincipalDeactivatedEvent` revokes their API keys
 * (RevokeDeactivatedPrincipalApiKeysListener). A principal already deactivated with the account
 * becomes `offboarded` as well. Runs in the caller's transaction with the membership delete.
 */
final class DeactivateOrganisationMembershipPrincipalAction
{
    public function __construct(
        private readonly PrincipalDirectoryContract $principalDirectory,
    ) {}

    public function execute(Organisation $organisation, User $user): void
    {
        $principal = Principal::query()
            ->where('type', PrincipalTypeEnum::User->value)
            ->where('organisation_id', $organisation->getKey())
            ->where('user_id', $user->getKey())
            ->first();

        if ($principal !== null) {
            $this->principalDirectory->deactivate($principal, DeactivationReasonEnum::Offboarded);

            // The package keeps an earlier reason. One deactivated with the account (`admin`) is
            // now offboarded too: the membership is gone, so reactivating the account must not
            // revive it, and rejoining (forMember()) reopens it.
            Principal::query()
                ->whereKey($principal->getKey())
                ->where('deactivation_reason', DeactivationReasonEnum::Admin->value)
                ->update(['deactivation_reason' => DeactivationReasonEnum::Offboarded->value]);
        }
    }
}
