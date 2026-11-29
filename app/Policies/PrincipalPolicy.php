<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\PermissionEnum;
use App\Enums\PrincipalTypeEnum;
use App\Models\Principal;
use App\Models\User;
use Qiick\Access\EffectivePermissionResolver;

/**
 * Admin → Agents (#317): can-show-agents lists agent and service principals, can-manage-agents
 * creates and suspends them. Member and instance principals are never managed here.
 */
final class PrincipalPolicy
{
    public function __construct(
        private readonly EffectivePermissionResolver $permissionResolver,
    ) {}

    public function viewAny(User $actor): bool
    {
        return $this->isActiveWithPermission($actor, PermissionEnum::CanShowAgents->value);
    }

    public function create(User $actor): bool
    {
        return $this->isActiveWithPermission($actor, PermissionEnum::CanManageAgents->value);
    }

    public function delete(User $actor, Principal $principal): bool
    {
        return $this->isActiveWithPermission($actor, PermissionEnum::CanManageAgents->value)
            && in_array($principal->type, PrincipalTypeEnum::agentValues(), true);
    }

    private function isActiveWithPermission(User $actor, string $permission): bool
    {
        return (bool) $actor->is_active
            && $this->permissionResolver->hasPermission($actor, $permission);
    }
}
