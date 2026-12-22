<?php

declare(strict_types=1);

namespace App\Actions\Fortify;

use App\Models\User;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;

/** Recovery codes still protect enrolled passkeys when TOTP is cleared. */
final class DisableTotpAction extends DisableTwoFactorAuthentication
{
    public function __invoke($user): void
    {
        if (! $user instanceof User) {
            parent::__invoke($user);

            return;
        }

        $user->getConnection()->transaction(function () use ($user): void {
            $live = User::query()->lockForUpdate()->findOrFail($user->id);

            if (! $live->hasPasskeysEnabled()) {
                parent::__invoke($live);
            } elseif ($live->two_factor_secret !== null || $live->two_factor_confirmed_at !== null) {
                $live->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
                TwoFactorAuthenticationDisabled::dispatch($live);
            }

            $user->setRawAttributes($live->getAttributes(), true);
        });
    }
}
