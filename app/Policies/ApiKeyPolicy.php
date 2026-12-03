<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\PermissionEnum;
use App\Enums\PrincipalTypeEnum;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;
use Qiick\Access\EffectivePermissionResolver;

/**
 * Admin REST API keys belong to the instance_service principal. Any active admin with
 * can-manage-api-keys may create, rotate or revoke them; can-show-api-keys lists them.
 */
final class ApiKeyPolicy
{
    public function __construct(
        private readonly EffectivePermissionResolver $permissionResolver,
        private readonly OrganisationPerimeterService $perimeter,
    ) {}

    public function viewAny(User $actor): bool
    {
        return $this->isActiveWithPermission($actor, PermissionEnum::CanShowApiKeys->value);
    }

    public function create(User $actor): bool
    {
        return $this->isActiveWithPermission($actor, PermissionEnum::CanManageApiKeys->value);
    }

    public function update(User $actor, ApiKey $apiKey): bool
    {
        return $this->isActiveWithPermission($actor, PermissionEnum::CanManageApiKeys->value)
            && $this->ownsKeyInBoundary($actor, $apiKey)
            && $apiKey->isActive();
    }

    public function delete(User $actor, ApiKey $apiKey): bool
    {
        return $this->isActiveWithPermission($actor, PermissionEnum::CanManageApiKeys->value)
            && $this->ownsKeyInBoundary($actor, $apiKey);
    }

    private function ownsKeyInBoundary(User $actor, ApiKey $apiKey): bool
    {
        $ownerPrincipal = $apiKey->ownerPrincipal;

        if ($this->perimeter->hasInstanceAccess($actor)) {
            return true;
        }

        return $apiKey->organisation_id !== null && $apiKey->owner_id === $actor->id
            && $ownerPrincipal?->type === PrincipalTypeEnum::User->value
            && $this->perimeter->organisations($actor, 'manage')->whereKey($apiKey->organisation_id)->exists();
    }

    private function isActiveWithPermission(User $actor, string $permission): bool
    {
        return $actor->is_active
            && $this->permissionResolver->hasPermission($actor, $permission);
    }
}
