<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\PermissionEnum;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;
use Laravel\Passport\Client;
use Qiick\Access\EffectivePermissionResolver;

/**
 * Authorizes OAuth application (Passport client) administration. Clients of agent and service
 * principals are refused: Admin → Agents manages them (#317).
 */
class ApplicationPolicy
{
    public function __construct(
        private readonly EffectivePermissionResolver $permissionResolver,
        private readonly OrganisationPerimeterService $perimeter,
    ) {}

    public function viewAny(User $actor): bool
    {
        return $this->perimeter->hasInstanceAccess($actor) && $this->permissionResolver->hasPermission($actor, PermissionEnum::CanShowApplications->value);
    }

    public function create(User $actor): bool
    {
        return $this->perimeter->hasInstanceAccess($actor) && $this->permissionResolver->hasPermission($actor, PermissionEnum::CanCreateApplications->value);
    }

    public function update(User $actor, Client $application): bool
    {
        return $this->perimeter->hasInstanceAccess($actor) && $this->isApplication($application)
            && $this->permissionResolver->hasPermission($actor, PermissionEnum::CanEditApplications->value);
    }

    public function delete(User $actor, Client $application): bool
    {
        return $this->perimeter->hasInstanceAccess($actor) && $this->isApplication($application)
            && $this->permissionResolver->hasPermission($actor, PermissionEnum::CanDeleteApplications->value);
    }

    /**
     * An agent or service principal's client (#317) is not an application: editing it here could
     * add a redirect URI or the authorization code grant to a principal that has no login.
     */
    private function isApplication(Client $application): bool
    {
        return $application->getAttribute('principal_id') === null;
    }
}
