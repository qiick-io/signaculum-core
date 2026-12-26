<?php

declare(strict_types=1);

namespace App\Actions;

use App\Jobs\DeliverSignInCodeJob;
use App\Models\EmailLoginCode;
use App\Models\User;
use App\Services\LoginLockoutService;
use App\Services\SettingsRepositoryService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Hash;

/**
 * Issues a 6-digit email sign-in code when the instance allows it.
 *
 * Side effects: inserts a hashed `email_login_codes` row; ends the older codes of the address; queues EmailLoginCodeNotification
 * only when the email matches an active, unlocked, non-LDAP user. Every submitted
 * address takes the same password hashing path and receives the same response.
 */
final class SendEmailLoginCodeAction
{
    public const int CODE_LENGTH = 6;

    public function __construct(
        private readonly SettingsRepositoryService $settings,
        private readonly LoginLockoutService $loginLockoutService,
    ) {}

    public function execute(string $email): void
    {
        if (! $this->settings->isEmailCodeLoginEnabled()) {
            abort(404);
        }

        $normalizedEmail = strtolower(trim($email));
        $user = User::query()->where('email', $normalizedEmail)->first();

        $plainCode = str_pad((string) random_int(0, 999_999), self::CODE_LENGTH, '0', STR_PAD_LEFT);
        $codeHash = Hash::make($plainCode);

        if ($user === null || ! (bool) $user->is_active || $user->isLdapSourced() || $this->loginLockoutService->isLocked($user)) {
            return;
        }

        $expireMinutes = (int) config('auth.email_login_code_expire_minutes', 10);

        $issuedCode = EmailLoginCode::query()->create([
            'email' => $normalizedEmail,
            'code_hash' => $codeHash,
            'expires_at' => Date::now()->addMinutes($expireMinutes),
            'delivery_secret' => $plainCode,
            'delivery_encryption' => EmailLoginCode::DELIVERY_ENCRYPTION,
        ]);

        EmailLoginCode::consumeUpTo($normalizedEmail, $issuedCode->id - 1);

        DeliverSignInCodeJob::dispatch($issuedCode->id);
    }
}
