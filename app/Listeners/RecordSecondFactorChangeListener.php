<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Enums\ActivityEventEnum;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Models\User;
use App\Notifications\SecondFactorChangedNotification;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;

/**
 * Make every second-factor change visible: an `auth` activity entry and a mail to the account
 * owner, for TOTP enable / confirm / replace / disable, recovery-code regeneration, and passkey
 * registration / deletion (#168).
 *
 * The console admin is the causer for forced resets. On the Admin API the activity
 * hook attributes the reset to the key's service account.
 *
 * Side effects: writes an activity entry (passkey id and name only, never secrets) and queues
 * SecondFactorChangedNotification.
 */
final class RecordSecondFactorChangeListener
{
    public function __construct(private readonly GenerateNewRecoveryCodes $generateRecoveryCodes) {}

    public function handle(
        TwoFactorAuthenticationEnabled|TwoFactorAuthenticationConfirmed|TwoFactorAuthenticationDisabled|RecoveryCodesGenerated|PasskeyRegistered|PasskeyDeleted $event,
    ): void {
        $user = $event->user;

        if (! $user instanceof User) {
            return;
        }

        if ($event instanceof PasskeyRegistered || $event instanceof PasskeyDeleted) {
            $this->updateRecoveryCodes($user, $event instanceof PasskeyRegistered);
        }

        $secondFactorChange = match (true) {
            $event instanceof TwoFactorAuthenticationEnabled => ActivityEventEnum::TwoFactorEnabled,
            $event instanceof TwoFactorAuthenticationConfirmed => request()->attributes->get(RequireIdentityConfirmationMiddleware::TOTP_REPLACEMENT) === true
                ? ActivityEventEnum::TwoFactorReplaced : ActivityEventEnum::TwoFactorConfirmed,
            $event instanceof TwoFactorAuthenticationDisabled => ActivityEventEnum::TwoFactorDisabled,
            $event instanceof RecoveryCodesGenerated => ActivityEventEnum::RecoveryCodesRegenerated,
            $event instanceof PasskeyRegistered => ActivityEventEnum::PasskeyRegistered,
            $event instanceof PasskeyDeleted => ActivityEventEnum::PasskeyDeleted,
        };

        // The default guard: the web user, or on /api/v1 the admin the key acts as; the activity
        // hook then replaces that causer with the key's service account.
        $signedInUser = Auth::user();

        activity()
            ->causedBy($signedInUser instanceof User ? $signedInUser : $user)
            ->performedOn($user)
            ->useLog('auth')
            ->event($secondFactorChange->value)
            ->withProperties($event instanceof PasskeyRegistered || $event instanceof PasskeyDeleted ? [
                'passkey_id' => $event->passkey->getKey(),
                'passkey_name' => $event->passkey->name,
            ] : [])
            ->log('Second factor changed');

        $user->notify((new SecondFactorChangedNotification($secondFactorChange))->afterCommit());
    }

    private function updateRecoveryCodes(User $user, bool $isRegistration): void
    {
        $user->getConnection()->transaction(function () use ($user, $isRegistration): void {
            $live = User::query()->lockForUpdate()->findOrFail($user->id);

            if ($isRegistration && ! $live->hasRecoveryCodes() && $live->hasPasskeysEnabled()) {
                ($this->generateRecoveryCodes)($live);
            } elseif (! $isRegistration && $live->hasRecoveryCodes() && $live->two_factor_secret === null
                && ! $live->hasPasskeysEnabled()) {
                $live->forceFill(['two_factor_recovery_codes' => null])->save();
            }
        });
    }
}
