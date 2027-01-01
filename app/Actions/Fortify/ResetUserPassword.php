<?php

declare(strict_types=1);

namespace App\Actions\Fortify;

use App\Actions\RevokeOnPasswordChangeAction;
use App\Concerns\PasswordValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

/**
 * Fortify action that validates and stores a new password after a reset link.
 * Keeps the upstream Fortify class name; wiring lives in FortifyServiceProvider.
 *
 * Side effects: revokes personal API keys and OAuth grants and ends every browser / OIDC session.
 */
class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    public function __construct(
        private readonly RevokeOnPasswordChangeAction $revokeOnPasswordChangeAction,
    ) {}

    /**
     * Validate and reset the user's forgotten password.
     *
     * @param  array<string, string>  $input
     *
     * @throws ValidationException when the account is directory-managed or the recovery address changed
     */
    public function reset(User $user, array $input): void
    {
        if ($user->isLdapSourced()) {
            throw ValidationException::withMessages([
                'email' => __('This account\'s password is managed by the directory. Contact your administrator.'),
            ]);
        }

        Validator::make($input, [
            'password' => $this->passwordRules($user),
        ])->validate();

        $recoveryEmail = $user->email;
        $user->getConnection()->transaction(function () use ($user, $input, $recoveryEmail): void {
            // Key issuance takes the same user lock before it creates a personal key.
            $user->refreshForUpdate();

            if ($user->email !== $recoveryEmail || ! $user->hasVerifiedEmail() || $user->isLdapSourced()) {
                throw ValidationException::withMessages(['email' => __('passwords.token')]);
            }

            $user->forceFill(['password' => $input['password']])->save();

            $this->revokeOnPasswordChangeAction->execute($user, actor: $user);
        });
    }
}
