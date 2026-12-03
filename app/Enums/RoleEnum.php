<?php

declare(strict_types=1);

namespace App\Enums;

use Qiick\Access\EffectivePermissionResolver;

/**
 * Built-in roles assigned in the platform team. Organisation membership roles provision live
 * resource grants. {@see EffectivePermissionResolver} gives web super-admins the permission bypass.
 */
enum RoleEnum: string
{
    case SuperAdmin = 'super-admin';
    case Admin = 'admin';
    case Reader = 'reader';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Default permission names. Resource policies still apply the organisation perimeter to
     * administrators and readers.
     *
     * @return list<PermissionEnum>
     */
    public function defaultPermissions(): array
    {
        return match ($this) {
            self::SuperAdmin, self::Admin => PermissionEnum::cases(),
            self::Reader => array_values(array_filter(
                PermissionEnum::cases(),
                fn (PermissionEnum $permission): bool => $permission->isShowPermission(),
            )),
        };
    }
}
