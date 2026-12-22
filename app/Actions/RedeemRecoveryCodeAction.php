<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;

/** Serialize recovery-code redemption across sign-in and factor confirmation. */
final class RedeemRecoveryCodeAction
{
    public function execute(User $user, #[\SensitiveParameter] string $code): bool
    {
        return $user->getConnection()->transaction(function () use ($user, $code): bool {
            $live = User::query()->lockForUpdate()->findOrFail($user->id);
            if (! $live->is_active || ! $live->hasEnabledTwoFactorAuthentication()) {
                return false;
            }

            $codes = $live->recoveryCodes();
            foreach ($codes as $index => $candidate) {
                if (! hash_equals($candidate, $code)) {
                    continue;
                }

                $live->forceFill([
                    'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(
                        json_encode(array_replace($codes, [$index => RecoveryCode::generate()]), JSON_THROW_ON_ERROR),
                    ),
                ])->save();
                $user->setRawAttributes($live->getAttributes(), true);
                RecoveryCodeReplaced::dispatch($user, $code);

                return true;
            }

            return false;
        });
    }
}
