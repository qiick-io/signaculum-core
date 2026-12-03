<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\PermissionEnum;
use App\Enums\PrincipalTypeEnum;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\Access\Principals\PrincipalDirectory;
use Qiick\ApiKeys\AuthorizationDecision;
use Qiick\ApiKeys\Contracts\ApiKeyRecordContract;
use Qiick\ApiKeys\Contracts\KeyAuthorizerContract;
use Qiick\ApiKeys\KeyContext;
use Qiick\ApiKeys\RateLimitDecision;
use Qiick\ApiKeys\ResourceRestrictions;
use Qiick\ApiKeys\Scope;
use Qiick\ApiKeys\ScopeSet;

/**
 * Signaculum's rules on top of qiick/laravel-api-keys' verification ({@see KeyAuthorizerContract}).
 *
 * Admin API keys are owned by the singleton `instance_service` principal (decision 2026-11-22 /
 * #229). A key acts only while that principal is active and at least one active instance admin
 * exists, and it then acts as an instance admin: the creator while they still are one, otherwise
 * any other ({@see actingAdminFor()}). Demoting the creator alone does not revoke the key.
 * Instance keys carry their powers in their scopes alone, so the scope ceiling is the scopes the
 * product knows; Signaculum stores no resource restrictions, so any it finds is refused.
 */
final class ApiKeyAuthorizerService implements KeyAuthorizerContract
{
    public function __construct(
        private readonly InstanceAdminPresenceService $instanceAdminPresenceService,
        private readonly EffectivePermissionResolver $effectivePermissionResolver,
        private readonly PrincipalDirectory $principalDirectory,
        private readonly OrganisationPerimeterService $perimeter,
    ) {}

    public function authorizeActor(ApiKeyRecordContract $record, KeyContext $context): AuthorizationDecision
    {
        if (! $record instanceof ApiKey) {
            return AuthorizationDecision::deny(__('API key owner may not use the API.'));
        }

        $ownerPrincipal = $record->ownerPrincipal;

        if (
            $ownerPrincipal === null
            || $ownerPrincipal->organisation_id !== $record->organisation_id
            || $ownerPrincipal->type !== ($record->organisation_id === null
                ? PrincipalTypeEnum::InstanceService->value
                : PrincipalTypeEnum::User->value)
            // The package's live check: not deactivated, not expired, and its owner chain active.
            || ! $this->principalDirectory->isActive((string) $ownerPrincipal->getKey())
            || $this->actingAdminFor($record) === null
        ) {
            return AuthorizationDecision::deny(__('API key owner may not use the API.'));
        }

        return AuthorizationDecision::allow();
    }

    public function authorizeScopes(ApiKeyRecordContract $record, ScopeSet $granted, ?Scope $required, KeyContext $context): AuthorizationDecision
    {
        return AuthorizationDecision::allow();
    }

    public function authorizeCredentialCeiling(ApiKeyRecordContract $record, ScopeSet $granted, ?Scope $required, KeyContext $context): AuthorizationDecision
    {
        return $record instanceof ApiKey && $this->perimeter->allowsAdminCredential($record)
            ? AuthorizationDecision::allow()
            : AuthorizationDecision::deny(__('API key owner may not use the API.'));
    }

    /**
     * @param  list<string>  $knownScopes
     * @return list<string>
     */
    public function scopesCreatorMayGrant(ApiKeyRecordContract $record, array $knownScopes, KeyContext $context): array
    {
        return $knownScopes;
    }

    /**
     * Empty: the package applies the key's own per-minute, per-day and per-month limits, and
     * `api-keys.default_rate_limit_per_minute` when the key has none.
     *
     * @return list<RateLimitDecision>
     */
    public function rateLimit(ApiKeyRecordContract $record, KeyContext $context): array
    {
        return [];
    }

    public function authorizeResources(ApiKeyRecordContract $record, ResourceRestrictions $resources, KeyContext $context): AuthorizationDecision
    {
        return AuthorizationDecision::deny(__('API key restrictions are not supported.'));
    }

    /**
     * The instance admin a key acts as: its creator while they are still an active admin who may
     * manage API keys, otherwise the first other active instance admin; null when there is none.
     */
    public function actingAdminFor(ApiKey $apiKey): ?User
    {
        if ($apiKey->organisation_id !== null) {
            $owner = $apiKey->owner()->useWritePdo()->first();
            $principal = $apiKey->ownerPrincipal;

            return $owner !== null && $principal?->user_id === $owner->id
                && $this->instanceAdminPresenceService->isActiveInstanceAdmin($owner) ? $owner : null;
        }

        $creator = $apiKey->creator;

        if (
            $creator instanceof User
            && $creator->is_active
            && $this->effectivePermissionResolver->hasPermission($creator, PermissionEnum::CanManageApiKeys->value)
        ) {
            return $creator;
        }

        return $this->instanceAdminPresenceService->firstActiveInstanceAdmin();
    }
}
