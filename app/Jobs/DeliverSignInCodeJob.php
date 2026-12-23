<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\EmailLoginCode;
use App\Models\User;
use App\Notifications\EmailLoginCodeNotification;
use App\Services\LoginLockoutService;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;

/** Delivers a code from its short-lived encrypted outbox value. */
final class DeliverSignInCodeJob implements ShouldQueueAfterCommit
{
    use Queueable;

    /** A worker killed in mid-job, or a mail server that is briefly down, must not lose the mail. */
    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 30];

    public function __construct(public readonly int $codeId) {}

    public function handle(LoginLockoutService $lockout): void
    {
        $code = EmailLoginCode::query()->find($this->codeId);

        if ($code === null || $code->consumed_at !== null || $code->expires_at->isPast()
            || $code->delivery_encryption !== EmailLoginCode::DELIVERY_ENCRYPTION || $code->delivery_secret === null) {
            return;
        }

        $user = User::query()->where('email', $code->email)->first();

        if ($user !== null && $user->is_active && ! $user->isLdapSourced() && ! $lockout->isLocked($user)) {
            $user->notifyNow(new EmailLoginCodeNotification(
                $code->delivery_secret,
                (int) config('auth.email_login_code_expire_minutes', 10),
            ));
        }

        $code->forceFill(['delivery_secret' => null, 'delivery_encryption' => null])->save();
    }
}
