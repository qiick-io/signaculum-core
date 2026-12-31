<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PrincipalTypeEnum;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Date;
use Qiick\ApiKeys\Enums\ApiKeyRevocationReasonEnum;

/**
 * Revokes API keys for good (qiick/laravel-api-keys security checklist): a person's own keys on
 * deactivation (`admin`, or `system` when no person acts) and account recovery (`security`,
 * `two_factor_reset`), and the keys of deactivated principals (`owner`). Reactivation never
 * restores a revoked key. Organisation, service, agent and instance keys the person does not own
 * stay valid.
 *
 * Side effects: sets `revoked_at`, `revoked_by` and `revocation_reason` and writes a `revoked`
 * entry in the `api-keys` activity log per key, caused by the actor when there is one.
 */
final class RevokeUserOwnApiKeysAction
{
    public function execute(User $user, ApiKeyRevocationReasonEnum $reason, ?User $actor = null): void
    {
        $this->revoke(ApiKey::query()->whereHas('ownerPrincipal', static fn (Builder $principals) => $principals
            ->where('user_id', $user->getKey())
            ->where('type', PrincipalTypeEnum::User->value)), $reason, $actor);
    }

    /** @param list<string> $principalIds */
    public function executeForPrincipals(array $principalIds, ApiKeyRevocationReasonEnum $reason, ?User $actor = null): void
    {
        $this->revoke(ApiKey::query()->whereIn('owner_principal_id', $principalIds), $reason, $actor);
    }

    /** @param Builder<ApiKey> $apiKeys */
    private function revoke(Builder $apiKeys, ApiKeyRevocationReasonEnum $reason, ?User $actor): void
    {
        foreach ($apiKeys->whereNull('revoked_at')->get() as $apiKey) {
            $apiKey->forceFill([
                'revoked_at' => Date::now(),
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

            $activity->log('API key revoked');
        }
    }
}
