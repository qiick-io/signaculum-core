<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\PermissionEnum;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Access\OrganisationPerimeterService;
use App\Services\Authorization\RoleGrantService;
use App\Services\Authorization\SuperAdminGuardService;
use Qiick\Access\EffectivePermissionResolver;

/**
 * Admin decisions on instance user groups (externa-core abilities, Signaculum permissions).
 *
 * Record abilities enforce the grant ceiling because group management can
 * change who inherits its roles.
 */
final class UserGroupPolicy
{
    public function __construct(
        private readonly EffectivePermissionResolver $permissionResolver,
        private readonly SuperAdminGuardService $superAdminGuard,
        private readonly OrganisationPerimeterService $perimeter,
        private readonly RoleGrantService $roleGrants,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->permissionResolver->hasPermission($user, PermissionEnum::CanShowGroups->value);
    }

    public function create(User $user): bool
    {
        return $this->permissionResolver->hasPermission($user, PermissionEnum::CanCreateGroups->value);
    }

    public function update(User $user, UserGroup $group): bool
    {
        return $this->permissionResolver->hasPermission($user, PermissionEnum::CanEditGroups->value)
            && $this->canTouch($user, $group);
    }

    public function delete(User $user, UserGroup $group): bool
    {
        return $this->permissionResolver->hasPermission($user, PermissionEnum::CanDeleteGroups->value)
            && $this->canTouch($user, $group);
    }

    /**
     * The permission alone, checked before a trashed group is looked up, so a user without it
     * cannot tell an existing group id from a missing one (403 either way).
     */
    public function restoreAny(User $user): bool
    {
        return $this->permissionResolver->hasPermission($user, PermissionEnum::CanRestoreGroups->value);
    }

    public function restore(User $user, UserGroup $group): bool
    {
        return $this->restoreAny($user) && $this->canTouch($user, $group);
    }

    /**
     * The permission alone; see {@see self::restoreAny()}.
     */
    public function forceDeleteAny(User $user): bool
    {
        return $this->permissionResolver->hasPermission($user, PermissionEnum::CanForceDeleteGroups->value);
    }

    public function forceDelete(User $user, UserGroup $group): bool
    {
        return $this->forceDeleteAny($user) && $this->canTouch($user, $group);
    }

    /**
     * The group's boundary and all roles it carries limit who can manage it.
     */
    private function canTouch(User $user, UserGroup $group): bool
    {
        if ($this->perimeter->hasInstanceAccess($user)) {
            return true;
        }

        return $group->organisation_id !== null
            && $this->perimeter->organisations($user, 'manage')->whereKey($group->organisation_id)->exists()
            && ! $this->superAdminGuard->hasSuperAdminGroup([$group->id])
            && $this->roleGrants->canGrantRoles($user, array_values($group->roles()->useWritePdo()->pluck('roles.id')->map(intval(...))->all()), $group->organisation_id);
    }
}
