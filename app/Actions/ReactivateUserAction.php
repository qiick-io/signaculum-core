<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PrincipalTypeEnum;
use App\Models\OrganisationMembership;
use App\Models\Principal;
use App\Models\User;
use App\Services\Access\ResourceEnrollmentService;
use App\Services\ErasureOrchestratorService;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Enums\DeactivationReasonEnum;

/**
 * Reactivate a previously deactivated IdP account so login is allowed again. Tokens and
 * sessions stay revoked; the user must sign in fresh.
 *
 * Product rule on top of qiick/laravel-access' PrincipalDirectoryContract (which only reactivates an
 * `offboarded` principal on re-membership): reactivating the user undoes only what deactivating
 * the user did. It reactivates the membership principals deactivated as `admin`
 * ({@see DeactivateUserAction}), in organisations the user still belongs to that are not
 * deleted; a principal offboarded (left or deleted organisation), erased, expired or deactivated
 * with its owner stays inactive. The package offers no reactivation API, so the update is
 * conditional on the reason, like the directory's own.
 */
final class ReactivateUserAction
{
    public function __construct(private readonly ResourceEnrollmentService $enrollment) {}

    public function execute(User $user): void
    {
        DB::transaction(function () use ($user): void {
            // The same user-row lock as deactivation and a new membership's principal, so the
            // account and its principals change together.
            // The transition is written on the locked row, never on the caller's copy, which may
            // already read `true` and make Eloquent skip the write.
            // An account being erased stays locked out until its case completes (#220).
            app(ErasureOrchestratorService::class)->lockLiveUser($user);
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $lockedUser->forceFill(['is_active' => true])->save();

            // One statement, bound to the memberships that exist when it runs: a removal committed
            // meanwhile (which also marks the principal `offboarded`) is never revived. whereHas
            // applies the soft-delete scope: a deleted organisation's principal stays offboarded.
            Principal::query()
                ->where('type', PrincipalTypeEnum::User->value)
                ->where('user_id', $user->getKey())
                ->whereIn('organisation_id', OrganisationMembership::query()
                    ->where('user_id', $user->getKey())
                    ->whereHas('organisation')
                    ->select('organisation_id'))
                ->whereNotNull('deactivated_at')
                ->where('deactivation_reason', DeactivationReasonEnum::Admin->value)
                ->update(['deactivated_at' => null, 'deactivation_reason' => null]);

            OrganisationMembership::query()->where('user_id', $lockedUser->id)->whereHas('organisation')
                ->whereIn('organisation_id', $lockedUser->principals()->where('type', PrincipalTypeEnum::User->value)
                    ->whereNull('deactivated_at')->select('organisation_id'))
                ->eachById(fn (OrganisationMembership $membership) => $this->enrollment->synchroniseMembership($membership, $lockedUser));
        });

        $user->refresh();
    }
}
