<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\InstanceAdminDemotionReasonEnum;
use App\Models\ApiKey;
use App\Models\OidcSession;
use App\Models\Principal;
use App\Models\User;
use App\Services\Authorization\SuperAdminGuardService;
use App\Services\InstanceAdminDemotionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Passport;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\ApiKeys\Enums\ApiKeyRevocationReasonEnum;

/**
 * Deactivate an IdP account: refuse further login, revoke Passport tokens, clear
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
    ) {}

    /**
     * Revokes tokens and API keys, deletes sessions, queues back-channel logout and
     * reports instance admin demotion. Account deletion handles issuer revocation itself
     * so its erasure transaction records the keys and sends the deletion notice.
     *
     * @param  User|null  $actor  the person who asks for it; null for system work and account deletion
     *
     * @throws ValidationException when the target is the last active super-admin or the actor
     */
    public function execute(User $user, ?User $actor = null, bool $shouldRevokeInstallationKeys = true): void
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
            fn () => $this->deactivate($user, $actor, $shouldRevokeInstallationKeys),
        );
    }

    private function deactivate(User $user, ?User $actor, bool $shouldRevokeInstallationKeys): void
    {
        DB::transaction(function () use ($user, $actor, $shouldRevokeInstallationKeys): void {
            // The lock a new membership's principal reads the account state under. Every write
            // goes to the locked row, never to the caller's copy, which may already read `false`
            // and make Eloquent skip the write.
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $lockedUser->forceFill(['is_active' => false])->save();

            // Through the directory, so owned principals follow and PrincipalDeactivatedEvent revokes keys.
            Principal::query()
                ->where('user_id', $user->getKey())
                ->whereNull('deactivated_at')
                ->get()
                ->each(fn (Principal $principal) => $this->principalDirectory->deactivate($principal, DeactivationReasonEnum::Admin));

            if ($shouldRevokeInstallationKeys) {
                $this->revokeInstallationKeys($lockedUser, $actor);
            }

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
        });

        $user->refresh();
    }

    /** Installation keys belong to a shared principal, so revoke them by issuer. */
    private function revokeInstallationKeys(User $user, ?User $actor): void
    {
        $apiKeys = ApiKey::query()->where('created_by', $user->id)->whereNull('organisation_id')
            ->whereNull('revoked_at')->orderBy('id')->lockForUpdate()->get();

        foreach ($apiKeys as $apiKey) {
            $apiKey->forceFill([
                'revoked_at' => now(),
                'revocation_reason' => ApiKeyRevocationReasonEnum::Admin->value,
                'previous_key_hash' => null,
                'previous_key_valid_until' => null,
            ])->save();

            $audit = activity('api-keys')->performedOn($apiKey)->event('revoked')
                ->withProperties(['name' => $apiKey->name, 'scopes' => $apiKey->scopes, 'reason' => 'issuer_deactivated']);

            if ($actor !== null) {
                $audit->causedBy($actor);
            }

            $audit->log('API key revoked on account deactivation');
        }
    }
}
