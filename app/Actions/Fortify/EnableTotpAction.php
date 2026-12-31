<?php

declare(strict_types=1);

namespace App\Actions\Fortify;

use App\Models\User;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;

/**
 * Keep the codes issued with a passkey when Fortify starts TOTP enrollment. A confirmed authenticator is
 * never replaced in place: identity confirmation stages its replacement until the new code is verified.
 */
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
            if ($live->hasEnabledTwoFactorAuthentication()) {
                return;
            }

            $codes = $live->hasPasskeysEnabled() ? $live->two_factor_recovery_codes : null;
            parent::__invoke($live, $force);

            if ($codes !== null && $live->two_factor_recovery_codes !== $codes) {
                $live->forceFill(['two_factor_recovery_codes' => $codes])->save();
            }

            $user->setRawAttributes($live->getAttributes(), true);
        });
    }
}
