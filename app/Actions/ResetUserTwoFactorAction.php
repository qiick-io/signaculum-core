<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Passkeys\Actions\DeletePasskey;

/**
 * Clear second factors, recovery codes and sessions so the person can enrol again.
 */
final class ResetUserTwoFactorAction
{
    public function __construct(
        private readonly DisableTwoFactorAuthentication $disableTwoFactorAuthentication,
        private readonly DeletePasskey $deletePasskey,
        private readonly RevokeUserOidcGrantsAction $revokeGrants,
        private readonly EndAllUserBrowserSessionsAction $endBrowserSessions,
    ) {}

    public function execute(User $user): void
    {
        $user->getConnection()->transaction(function () use ($user): void {
            $live = User::query()->lockForUpdate()->findOrFail($user->id);

            foreach ($live->passkeys()->get() as $passkey) {
                ($this->deletePasskey)($live, $passkey);
            }

            ($this->disableTwoFactorAuthentication)($live);
            $this->revokeGrants->execute($live);
            $this->endBrowserSessions->execute($live);
        });
    }
}
