<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Passkeys\Actions\DeletePasskey;
use Qiick\ApiKeys\Enums\ApiKeyRevocationReasonEnum;

/**
 * Clear second factors, recovery codes, sessions and the person's own API keys so they can enrol again.
 */
final class ResetUserTwoFactorAction
{
    public function __construct(
        private readonly DisableTwoFactorAuthentication $disableTwoFactorAuthentication,
        private readonly DeletePasskey $deletePasskey,
        private readonly RevokeUserOidcGrantsAction $revokeGrants,
        private readonly EndAllUserBrowserSessionsAction $endBrowserSessions,
        private readonly RevokeUserOwnApiKeysAction $revokeOwnApiKeys,
    ) {}

    public function execute(User $user, ?User $actor = null): void
    {
        $user->getConnection()->transaction(function () use ($user, $actor): void {
            $live = User::query()->lockForUpdate()->findOrFail($user->id);

            foreach ($live->passkeys()->get() as $passkey) {
                ($this->deletePasskey)($live, $passkey);
            }

            ($this->disableTwoFactorAuthentication)($live);
            $this->revokeGrants->execute($live);
            $this->revokeOwnApiKeys->execute($live, $actor === null ? ApiKeyRevocationReasonEnum::System : ApiKeyRevocationReasonEnum::TwoFactorReset, $actor);
            $this->endBrowserSessions->execute($live);
        });
    }
}
