<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\Principal;
use App\Models\User;
use App\Services\Access\ResourceEnrollmentService;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Contracts\PrincipalDirectoryContract;

/**
 * The user's principal in an organisation, created on joining it, through qiick/laravel-access'
 * {@see PrincipalDirectoryContract::forMember()}: idempotent, and a principal offboarded by an earlier
 * departure is reactivated while the account is active. For a deactivated account the principal
 * is deactivated as `admin`, and stays so until the user is reactivated ({@see ReactivateUserAction}).
 */
final class EnsureOrganisationMembershipPrincipalAction
{
    public function __construct(
        private readonly ResourceEnrollmentService $enrollment,
    ) {}

    public function execute(Organisation $organisation, User $user): Principal
    {
        return DB::transaction(function () use ($organisation, $user): Principal {
            // The account state is read under the user-row lock that deactivation and reactivation
            // take, never from the caller's copy: a deactivation committed after the member was
            // loaded still counts.
            $storedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $membership = OrganisationMembership::query()->where('organisation_id', $organisation->id)
                ->where('user_id', $user->id)->firstOrFail();
            $principal = $this->enrollment->synchroniseMembership($membership, $storedUser);

            return Principal::query()->whereKey($principal->getKey())->firstOrFail();
        });
    }
}
