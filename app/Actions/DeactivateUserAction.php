<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\InstanceAdminDemotionReasonEnum;
use App\Enums\PrincipalTypeEnum;
use App\Events\ApiKeyCreatorDeactivatedEvent;
use App\Models\ApiKey;
use App\Models\OidcSession;
use App\Models\Principal;
use App\Models\User;
use App\Services\Authorization\SuperAdminGuardService;
use App\Services\InstanceAdminDemotionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Passport;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\ApiKeys\Enums\ApiKeyRevocationReasonEnum;

/**
 * Deactivate an IdP account: refuse further login, revoke Passport tokens and codes, clear
 * browser sessions, and fan out back-channel logout to every open client session.
 *
 * All of it happens in one transaction: either the account is deactivated and every relying
 * party gets its queued logout, or nothing changes and the admin can deactivate again.
 */
final class DeactivateUserAction
{
    public function __construct(
        private readonly DispatchBackChannelLogoutAction $dispatchBackChannelLogoutAction,
        private readonly SuperAdminGuardService $superAdminGuard,
        private readonly InstanceAdminDemotionService $instanceAdminDemotionService,
        private readonly PrincipalDirectoryContract $principalDirectory,
        private readonly RevokeUserOwnApiKeysAction $revokeUserOwnApiKeysAction,
    ) {}

    /**
     * Side effects: revokes the person's own API keys and the Admin API keys they created for
     * good (`admin`, or `system` without an actor), token revocation, session row deletes, queued
     * back-channel jobs, InstanceAdminDemotedEvent (`deactivated`) when the user was an instance
     * admin, and ApiKeyCreatorDeactivatedEvent naming the created keys that still worked.
     * Reactivation restores no key.
     *
     * @param  User|null  $actor  the person who asks for it; null for system work and account deletion
     *
     * @throws ValidationException when the target is the last active super-admin or the actor
     */
    public function execute(User $user, ?User $actor = null): void
    {
        if ($actor !== null && $actor->is($user)) {
            throw ValidationException::withMessages([
                'user' => __('You cannot deactivate your own account.'),
            ]);
        }

        if ($this->superAdminGuard->isLastActiveSuperAdmin($user)) {
            throw ValidationException::withMessages([
                'user' => __('Cannot deactivate the last super-admin.'),
            ]);
        }

        $this->instanceAdminDemotionService->track(
            [$user->getKey()],
            InstanceAdminDemotionReasonEnum::Deactivated,
            fn () => $this->deactivate($user, $actor),
        );
    }

    private function deactivate(User $user, ?User $actor): void
    {
        $revokedApiKeyPublicIds = DB::transaction(function () use ($user, $actor): array {
            // The lock a new membership's principal reads the account state under. Every write
            // goes to the locked row, never to the caller's copy, which may already read `false`
            // and make Eloquent skip the write.
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $lockedUser->forceFill(['is_active' => false])->save();

            // Before the principals, so the person's own keys carry the deactivation reason, not `owner`.
            $this->revokeUserOwnApiKeysAction->execute(
                $lockedUser,
                $actor === null ? ApiKeyRevocationReasonEnum::System : ApiKeyRevocationReasonEnum::Admin,
                $actor,
            );

            // Through the directory, so owned principals follow and PrincipalDeactivatedEvent revokes keys.
            Principal::query()
                ->where('user_id', $user->getKey())
                ->whereNull('deactivated_at')
                ->get()
                ->each(fn (Principal $principal) => $this->principalDirectory->deactivate($principal, DeactivationReasonEnum::Admin));

            // Codes approved earlier would otherwise still redeem, also after a reactivation. Codes
            // (the token family roots) before tokens: the order the grants and replay revocation lock in.
            Passport::authCode()->newQuery()->where('user_id', $user->getKey())
                ->where('revoked', false)->update(['revoked' => true]);
            Passport::deviceCode()->newQuery()->where('user_id', $user->getKey())
                ->where('revoked', false)->update(['revoked' => true]);

            $accessTokens = Passport::token()->newQuery()->where('user_id', $user->getKey());

            (clone $accessTokens)->where('revoked', false)->update(['revoked' => true]);
            Passport::refreshToken()->newQuery()->whereIn('access_token_id', $accessTokens->select('id'))
                ->where('revoked', false)->update(['revoked' => true]);

            DB::connection(config('session.connection'))
                ->table(config()->string('session.table'))
                ->where('user_id', $user->getKey())
                ->delete();

            $lockedUser->setRememberToken(Str::random(60));
            $lockedUser->save();

            // Every open client session gets its logout token, each with its own `sid`
            // (Back-Channel Logout 1.0 §2.4), including those that never wrote an OidcSession row.
            // The jobs are queued only once this transaction commits, so a failure here rolls the
            // whole deactivation back without notifying any relying party, and the admin retries.
            $this->dispatchBackChannelLogoutAction->execute($lockedUser);

            OidcSession::query()
                ->where('user_id', $user->getKey())
                ->whereNull('ended_at')
                ->update(['ended_at' => now()]);

            return $this->revokeCreatedInstanceApiKeys($lockedUser, $actor);
        });

        if ($revokedApiKeyPublicIds !== []) {
            ApiKeyCreatorDeactivatedEvent::dispatch($user->subject, $revokedApiKeyPublicIds);
        }

        $user->refresh();
    }

    /**
     * Instance keys belong to the instance service, but a deactivated admin's keys must not come
     * back with a reactivation (rule api-auth/deactivated-person-keys). Like a deletion, expired
     * keys are revoked too and left out of the announcement.
     *
     * @return list<string> the public IDs of the revoked keys that still worked
     */
    private function revokeCreatedInstanceApiKeys(User $user, ?User $actor): array
    {
        $reason = $actor === null ? ApiKeyRevocationReasonEnum::System : ApiKeyRevocationReasonEnum::Admin;
        $apiKeys = ApiKey::query()
            ->where('created_by', $user->getKey())
            ->whereHas('ownerPrincipal', static fn (Builder $principals) => $principals->where('type', PrincipalTypeEnum::InstanceService->value))
            ->whereNull('revoked_at')
            ->get();

        foreach ($apiKeys as $apiKey) {
            $apiKey->forceFill([
                'revoked_at' => now(),
                'revoked_by' => $actor?->getKey(),
                'revocation_reason' => $reason->value,
                'previous_key_hash' => null,
                'previous_key_valid_until' => null,
            ])->save();

            $activity = activity('api-keys')
                ->performedOn($apiKey)
                ->event('revoked')
                ->withProperties(['name' => $apiKey->name, 'scopes' => $apiKey->scopes, 'reason' => $reason->value]);
            if ($actor !== null) {
                $activity->causedBy($actor);
            }
            $activity->log('API key revoked on creator deactivation');
        }

        return array_values($apiKeys
            ->reject(static fn (ApiKey $apiKey): bool => $apiKey->isExpired())
            ->map(static fn (ApiKey $apiKey): string => $apiKey->public_id)
            ->all());
    }
}
