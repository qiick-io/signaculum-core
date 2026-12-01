<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Enums\RoleEnum;
use Qiick\Access\Contracts\RoleCatalogContract;

/**
 * Signaculum's role names for qiick/laravel-access ({@see RoleCatalogContract}).
 */
final class AccessRoleCatalogService implements RoleCatalogContract
{
    public function superAdminRoleName(): string
    {
        return RoleEnum::SuperAdmin->value;
    }
}
