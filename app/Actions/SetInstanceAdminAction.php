<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\InstanceAdminDemotionReasonEnum;
use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\Authorization\SuperAdminGuardService;
use App\Services\InstanceAdminDemotionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\Access\Resources\ResourceRoleWriteContextService;

/**
 * Grants or revokes the `super-admin` role (replaces the former `is_instance_admin` flag).
 * Only a super-admin may call this; refuses to remove the last active super-admin, and to revoke
 * a role that also comes from a group: the user would stay a super-admin.
 *
 * Side effects: a revocation that ends the user's instance admin status raises
 * InstanceAdminDemotedEvent (`role_revoked`) through {@see InstanceAdminDemotionService}.
 */
final class SetInstanceAdminAction
{
    public function __construct(
        private readonly EffectivePermissionResolver $permissionResolver,
        private readonly SuperAdminGuardService $superAdminGuard,
        private readonly InstanceAdminDemotionService $instanceAdminDemotionService,
        private readonly ResourceRoleWriteContextService $roles,
    ) {}

    /**
     * @throws AuthorizationException when the actor may not manage super-admins
     * @throws ValidationException when revoking the last active super-admin or a role a group grants, or promoting a user who holds another role
     */
    public function execute(User $user, bool $isInstanceAdmin, ?User $actor = null): void
    {
        $isTrustedConsole = $actor === null && app()->runningInConsole();

        if (! $isTrustedConsole && ! $this->superAdminGuard->canManageSuperAdmins($actor)) {
            throw new AuthorizationException;
        }

        $holdsSuperAdmin = $this->permissionResolver->isSuperAdmin($user);

        if (! $isInstanceAdmin && $holdsSuperAdmin && $this->superAdminGuard->isLastActiveSuperAdmin($user)) {
            throw ValidationException::withMessages([
                'user' => __('At least one super-admin must remain.'),
            ]);
        }

        $grantingGroups = $isInstanceAdmin ? [] : $this->superAdminGuard->superAdminGroupNames($user);

        if ($grantingGroups !== []) {
            throw ValidationException::withMessages([
                'user' => __('This user is a super-admin through a group (:groups). Remove them from the group, or remove the role from the group.', [
                    'groups' => implode(', ', $grantingGroups),
                ]),
            ]);
        }

        $this->instanceAdminDemotionService->track([$user->getKey()], InstanceAdminDemotionReasonEnum::RoleRevoked, function () use ($user, $isInstanceAdmin, $actor): void {
            // Super-admin stands alone and the last effective one stays (qiick/laravel-access):
            // promoting a user who holds another role is refused until that role is removed.
            $this->superAdminGuard->guardRoleWrite([$user], function () use ($user, $isInstanceAdmin): void {
                $this->roles->run($user, function () use ($user, $isInstanceAdmin): void {
                    if ($isInstanceAdmin) {
                        $user->assignRole(RoleEnum::SuperAdmin->value);
                    } else {
                        $user->removeRole(RoleEnum::SuperAdmin->value);
                    }
                });
            }, $actor, 'user');
        });
    }
}
