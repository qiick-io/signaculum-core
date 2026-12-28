<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\PermissionEnum;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;
use Qiick\Access\EffectivePermissionResolver;

/**
 * Authorizes instance settings (general, localization, security, appearance, LDAP, webhooks, email templates).
 */
class SettingPolicy
{
    public const string UPDATE_ABILITY = 'update-instance-settings';

    public function __construct(
        private readonly EffectivePermissionResolver $permissionResolver,
        private readonly OrganisationPerimeterService $perimeter,
    ) {}

    public function update(User $user): bool
    {
        return $this->perimeter->hasInstanceAccess($user) && $this->permissionResolver->hasPermission($user, PermissionEnum::CanManageSettings->value);
    }
}
