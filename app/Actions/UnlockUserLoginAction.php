<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ActivityEventEnum;
use App\Models\User;
use App\Services\LoginLockoutService;

/**
 * Admin unlock: clear failed-login counter and lock expiry so the user can sign in again.
 *
 * Side effect: records an `unlocked` activity entry when there was something to clear.
 */
final class UnlockUserLoginAction
{
    public function __construct(private readonly LoginLockoutService $loginLockoutService) {}

    public function execute(User $user): void
    {
        $wasLimited = $user->failed_login_attempts > 0 || $user->locked_until !== null;
        $this->loginLockoutService->clear($user);

        if ($wasLimited) {
            activity()->performedOn($user)->useLog('auth')->event(ActivityEventEnum::Unlocked->value)->log('Account unlocked');
        }
    }
}
