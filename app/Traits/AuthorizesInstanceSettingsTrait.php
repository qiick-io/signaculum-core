<?php

declare(strict_types=1);

namespace App\Traits;

use App\Policies\SettingPolicy;

/**
 * Shared authorization for the instance settings form requests (SettingPolicy: instance admins).
 */
trait AuthorizesInstanceSettingsTrait
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can(SettingPolicy::UPDATE_ABILITY);
    }
}
