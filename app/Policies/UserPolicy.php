<?php

declare(strict_types=1);

namespace App\Policies;

use App\Data\UserDirectoryEntryData;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;
use App\Services\Authorization\SuperAdminGuardService;
use Qiick\Access\EffectivePermissionResolver;

/**
 * Authorizes IdP user administration. Super-admins are protected from delegated
 * admins; impersonation may only target accounts whose effective permissions are
 * a subset of the actor's and who hold no instance Spatie role.
 */
class UserPolicy
{
    public function __construct(
        private readonly EffectivePermissionResolver $permissionResolver,
        private readonly SuperAdminGuardService $superAdminGuard,
        private readonly OrganisationPerimeterService $perimeter,
    ) {}

    public function viewAny(User $actor): bool
    {
        return $this->permissionResolver->hasPermission($actor, PermissionEnum::CanShowUsers->value);
    }

    public function view(User $actor, User $target): bool
    {
        return $this->viewAny($actor) && $this->perimeter->visibleUsers($actor, 'manage')->whereKey($target->id)->exists();
    }

    public function create(User $actor): bool
    {
        return $this->permissionResolver->hasPermission($actor, PermissionEnum::CanCreateUsers->value)
            && $this->perimeter->hasInstanceAccess($actor);
    }

    public function update(User $actor, User $target): bool
    {
        return $this->canUpdateUser($actor, $target);
    }

    public function impersonate(User $actor, User $target): bool
    {
        return $this->canImpersonateUser($actor, $target);
    }

    /** Directory abilities use projected facts only to render the row's controls. */
    public function canUpdateDirectoryEntry(User $actor, UserDirectoryEntryData $entry): bool
    {
        return $this->canUpdateUser($actor, $entry->user, $entry);
    }

    public function canImpersonateDirectoryEntry(User $actor, UserDirectoryEntryData $entry): bool
    {
        return $this->canImpersonateUser($actor, $entry->user, $entry);
    }

    private function canUpdateUser(User $actor, User $target, ?UserDirectoryEntryData $entry = null): bool
    {
        if (! $this->permissionResolver->hasPermission($actor, PermissionEnum::CanEditUsers->value)) {
            return false;
        }

        return ($entry->isWithinManagedPerimeter ?? $this->perimeter->canManageUser($actor, $target))
            && ($entry === null
                ? ! $this->superAdminGuard->isProtectedFrom($actor, $target)
                : ! $entry->holdsSuperAdminRole || $this->superAdminGuard->canManageSuperAdmins($actor));
    }

    /**
     * Impersonation: permission required; cannot target oneself, an inactive user,
     * anyone with an instance role, or anyone whose effective permissions are not
     * a subset of the actor's.
     */
    private function canImpersonateUser(User $actor, User $target, ?UserDirectoryEntryData $entry = null): bool
    {
        if (! $this->permissionResolver->hasPermission($actor, PermissionEnum::CanImpersonateUsers->value)) {
            return false;
        }

        if ($actor->is($target) || ! $target->is_active
            || ! ($entry->isWithinManagedPerimeter ?? $this->perimeter->canManageUser($actor, $target))) {
            return false;
        }

        if ($entry?->hasAccessAssignments === false) {
            return true;
        }

        $targetRoleNames = $this->permissionResolver->roleNamesFor($target);

        foreach (RoleEnum::values() as $instanceRole) {
            if (in_array($instanceRole, $targetRoleNames, true)) {
                return false;
            }
        }

        $actorPermissions = $this->permissionResolver->permissionsFor($actor);
        $targetPermissions = $this->permissionResolver->permissionsFor($target);

        foreach ($targetPermissions as $permission) {
            if (! in_array($permission, $actorPermissions, true)) {
                return false;
            }
        }

        return true;
    }
}
