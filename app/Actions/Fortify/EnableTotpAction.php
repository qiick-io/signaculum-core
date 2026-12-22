<?php

declare(strict_types=1);

namespace App\Actions\Fortify;

use App\Models\User;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;

/** Keep the codes issued with a passkey when Fortify starts TOTP enrollment. */
final class EnableTotpAction extends EnableTwoFactorAuthentication
{
    public function __invoke($user, $force = false): void
    {
        if (! $user instanceof User) {
            parent::__invoke($user, $force);

            return;
        }

        $user->getConnection()->transaction(function () use ($user, $force): void {
            $live = User::query()->lockForUpdate()->findOrFail($user->id);
            $codes = $live->hasPasskeysEnabled() ? $live->two_factor_recovery_codes : null;
            parent::__invoke($live, $force);

            if ($codes !== null && $live->two_factor_recovery_codes !== $codes) {
                $live->forceFill(['two_factor_recovery_codes' => $codes])->save();
            }

            $user->setRawAttributes($live->getAttributes(), true);
        });
    }
}
