<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Services\OidcSessionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Sign one of the user's other browsers out and fan out back-channel logout for its `sid`.
 * Laravel shares one remember token per user, so every remaining browser, including
 * the one requesting the sign-out, needs to sign in again when its session expires.
 */
final class RevokeBrowserSessionAction
{
    public function __construct(
        private readonly OidcSessionService $oidcSessionService,
        private readonly DispatchBackChannelLogoutAction $dispatchBackChannelLogoutAction,
    ) {}

    public function execute(User $user, string $sessionId): void
    {
        $oidcSessionId = $this->oidcSessionService->oidcSessionIdForLaravelSession($sessionId);

        // A remember cookie can outlive its session row, so always rotate the token.
        $user->setRememberToken(Str::random(60));
        throw_unless($user->save(), RuntimeException::class, 'Unable to rotate the remember token.');

        DB::connection(config('session.connection'))
            ->table((string) config('session.table'))
            ->where('user_id', $user->getKey())
            ->where('id', $sessionId)
            ->delete();

        if ($oidcSessionId !== null) {
            $this->dispatchBackChannelLogoutAction->execute($user, $oidcSessionId);
            $this->oidcSessionService->markEnded($oidcSessionId);
        }
    }
}
