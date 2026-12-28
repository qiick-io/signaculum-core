<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Models\Role;
use App\Models\User;
use App\Services\Access\PlatformTeamResolverService;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\EffectivePermissionResolver;

/** Limits delegated group grants to permissions the actor holds in the group's boundary. */
final readonly class RoleGrantService
{
    public function __construct(
        private EffectivePermissionResolver $permissions,
        private SuperAdminGuardService $superAdminGuard,
        private TeamContextContract $teams,
    ) {}

    /** @param list<int|string> $roleIds */
    public function canGrantRoles(User $actor, array $roleIds, ?string $organisationId): bool
    {
        if ($roleIds === [] || $this->superAdminGuard->canManageSuperAdmins($actor)) {
            return true;
        }

        $previousTeam = $this->teams->currentId();

        try {
            $this->teams->switchTo(PlatformTeamResolverService::TEAM_ID);
            $heldPermissions = $this->permissions->permissionsFor($actor);

            if ($organisationId !== null) {
                $this->teams->switchTo($organisationId);
                $heldPermissions = [...$heldPermissions, ...$this->permissions->permissionsFor($actor)];
            }
        } finally {
            $this->teams->switchTo($previousTeam);
        }

        return Role::query()->useWritePdo()->whereKey($roleIds)
            ->whereHas('permissions', fn ($permissions) => $permissions->whereNotIn('permissions.name', $heldPermissions))
            ->doesntExist();
    }
}
