<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\WebhookEventEnum;
use App\Models\User;
use App\Notifications\AccountEmailChangedNotification;
use App\Services\ErasureOrchestratorService;
use App\Services\WebhookDispatcherService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/** Saves the profile and invalidates grants and other sessions after an email change. */
final readonly class UpdateOwnProfileAction
{
    public function __construct(
        private RevokeOnPasswordChangeAction $revokeCredentialGrants,
        private WebhookDispatcherService $webhooks,
        private ErasureOrchestratorService $erasureOrchestrator,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes  validated profile fields
     * @return bool Whether the browser's locale cookie needs updating.
     *
     * @throws ValidationException when the account is being erased
     */
    public function execute(User $user, array $attributes, string $sessionId): bool
    {
        return DB::transaction(function () use ($user, $attributes, $sessionId): bool {
            $this->erasureOrchestrator->lockLiveUser($user);

            $previousEmail = $user->email;
            $user->fill($attributes);
            $hasChangedEmail = $user->isDirty('email');
            $hasChangedLocale = $user->isDirty('locale');

            if ($hasChangedEmail) {
                $user->email_verified_at = null;
            }

            $user->save();

            if ($hasChangedEmail) {
                $this->revokeCredentialGrants->execute($user, $sessionId);
                DB::afterCommit(function () use ($previousEmail, $user): void {
                    rescue(fn () => Notification::route('mail', $previousEmail)
                        ->notify((new AccountEmailChangedNotification)->locale($user->preferredLocale() ?? app()->getLocale())));
                    rescue(fn () => $user->sendEmailVerificationNotification());
                });
            }

            $this->webhooks->dispatch(WebhookEventEnum::UserUpdated, [
                'id' => $user->subject,
                'email' => $user->email,
                'name' => $user->name,
            ]);

            return $hasChangedLocale;
        });
    }
}
