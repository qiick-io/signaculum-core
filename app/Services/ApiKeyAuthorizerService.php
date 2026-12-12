<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\PrincipalTypeEnum;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\ApiKeys\AuthorizationDecisionData;
use Qiick\ApiKeys\Contracts\ApiKeyRecordContract;
use Qiick\ApiKeys\Contracts\KeyAuthorizerContract;
use Qiick\ApiKeys\KeyContextData;
use Qiick\ApiKeys\RateLimitDecisionData;
use Qiick\ApiKeys\ResourceRestrictionsData;
use Qiick\ApiKeys\ScopeData;
use Qiick\ApiKeys\ScopeSetData;

/**
 * Signaculum's rules on top of qiick/laravel-api-keys' verification ({@see KeyAuthorizerContract}).
 *
 * Installation keys are owned by the singleton `instance_service` principal. Each use
 * requires the issuing user to retain live instance access and the key to pass its own
 * installation ceiling. Organisation keys use their owning member and organisation ceiling.
 */
final class ApiKeyAuthorizerService implements KeyAuthorizerContract
{
    public function __construct(
        private readonly InstanceAdminPresenceService $instanceAdminPresenceService,
        private readonly PrincipalDirectoryContract $principalDirectory,
        private readonly OrganisationPerimeterService $perimeter,
    ) {}

    public function authorizeActor(ApiKeyRecordContract $record, KeyContextData $context): AuthorizationDecisionData
    {
        return $record instanceof ApiKey && $this->liveActorFor($record) !== null
            ? AuthorizationDecisionData::allow()
            : AuthorizationDecisionData::deny(__('API key owner may not use the API.'));
    }

    /** The principal and the user backing its authority must still be active. */
    public function liveActorFor(ApiKey $record): ?User
    {
        $ownerPrincipal = $record->ownerPrincipal;

        if (
            $ownerPrincipal === null
            || $ownerPrincipal->organisation_id !== $record->organisation_id
            || $ownerPrincipal->type !== ($record->organisation_id === null
                ? PrincipalTypeEnum::InstanceService->value
                : PrincipalTypeEnum::User->value)
            // The package's live check: not deactivated, not expired, and its owner chain active.
            || ! $this->principalDirectory->isActive((string) $ownerPrincipal->getKey())
        ) {
            return null;
        }

        return $this->actingAdminFor($record);
    }

    public function authorizeScopes(ApiKeyRecordContract $record, ScopeSetData $granted, ?ScopeData $required, KeyContextData $context): AuthorizationDecisionData
    {
        return AuthorizationDecisionData::allow();
    }

    public function authorizeCredentialCeiling(ApiKeyRecordContract $record, ScopeSetData $granted, ?ScopeData $required, KeyContextData $context): AuthorizationDecisionData
    {
        return $record instanceof ApiKey && $this->perimeter->allowsAdminCredential($record)
            ? AuthorizationDecisionData::allow()
            : AuthorizationDecisionData::deny(__('API key owner may not use the API.'));
    }

    /**
     * @param  list<string>  $knownScopes
     * @return list<string>
     */
    public function scopesCreatorMayGrant(ApiKeyRecordContract $record, array $knownScopes, KeyContextData $context): array
    {
        return $knownScopes;
    }

    /**
     * Empty: the package applies the key's own per-minute, per-day and per-month limits, and
     * `api-keys.default_rate_limit_per_minute` when the key has none.
     *
     * @return list<RateLimitDecisionData>
     */
    public function rateLimit(ApiKeyRecordContract $record, KeyContextData $context): array
    {
        return [];
    }

    public function authorizeResources(ApiKeyRecordContract $record, ResourceRestrictionsData $resources, KeyContextData $context): AuthorizationDecisionData
    {
        return AuthorizationDecisionData::deny(__('API key restrictions are not supported.'));
    }

    /**
     * The active user this key was issued to act as. An installation credential cannot
     * take over another administrator's authority if the issuer loses instance access.
     */
    public function actingAdminFor(ApiKey $apiKey): ?User
    {
        if ($apiKey->organisation_id !== null) {
            $owner = $apiKey->owner()->useWritePdo()->first();
            $principal = $apiKey->ownerPrincipal;

            return $owner !== null && $principal?->user_id === $owner->id
                && $this->instanceAdminPresenceService->isActiveInstanceAdmin($owner) ? $owner : null;
        }

        $creator = $apiKey->creator()->useWritePdo()->first();

        return $creator !== null && $this->perimeter->allowsInstallationIssuer($creator) ? $creator : null;
    }
}
