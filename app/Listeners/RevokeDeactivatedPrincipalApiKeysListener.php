<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Actions\RevokeUserOwnApiKeysAction;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Qiick\Access\Events\PrincipalDeactivatedEvent;
use Qiick\ApiKeys\Enums\ApiKeyRevocationReasonEnum;

/**
 * A key whose owner principal is deactivated stops at once (qiick/laravel-access adoption guide:
 * "revoke their API keys in a listener", api-keys reason `owner`): the principal's own keys and
 * those of every principal it owns, active or not.
 *
 * Keys a user deactivation already revoked with `admin` or `system` keep that reason.
 *
 * Side effects: see {@see RevokeUserOwnApiKeysAction}, with reason `owner` and the signed-in user.
 */
final class RevokeDeactivatedPrincipalApiKeysListener
{
    public function __construct(
        private readonly RevokeUserOwnApiKeysAction $revokeUserOwnApiKeysAction,
    ) {}

    public function handle(PrincipalDeactivatedEvent $event): void
    {
        $actor = Auth::user();

        $this->revokeUserOwnApiKeysAction->executeForPrincipals(
            [$event->principal->publicId, ...$event->ownedIds],
            ApiKeyRevocationReasonEnum::Owner,
            $actor instanceof User ? $actor : null,
        );
    }
}
