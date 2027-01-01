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
use Qiick\Access\Passwords\PasswordPolicyService;
use SensitiveParameter;

/**
 * Updates an IdP user's name and email from the admin drawer. A null password keeps the
 * current hash. Activation and instance-admin flags are separate actions.
 * LDAP-sourced users cannot receive a local password (#187).
 *
 * Side effects: queues `user.updated` webhooks when endpoints are subscribed. A
 * changed email sends a verification link to the new address and a notice to the old one. Setting a
 * new password also revokes personal API keys and OAuth grants and ends every browser / OIDC session.
 */
final class UpdateUserAction
{
    public function __construct(
        private readonly WebhookDispatcherService $webhookDispatcher,
        private readonly RevokeOnPasswordChangeAction $revokeOnPasswordChangeAction,
        private readonly PasswordPolicyService $passwordPolicy,
    ) {}

    /**
     * @throws ValidationException when setting a password on an LDAP-sourced user, the password breaks the policy, or the account is being erased
     */
    public function execute(
        User $user,
        string $firstName,
        ?string $lastName,
        string $email,
        #[SensitiveParameter] ?string $password,
        ?string $timezone = null,
        ?string $username = null,
        bool $hasUsername = false,
        ?User $actor = null,
    ): User {
        if ($user->isLdapSourced() && $password !== null) {
            throw ValidationException::withMessages([
                'password' => __('This account\'s password is managed by the directory. Contact your administrator.'),
            ]);
        }

        // Every caller (drawer, API) validates too; the action hashes explicitly so the `hashed`
        // cast never stores a caller's value as it is.
        $passwordHash = $password === null ? null : $this->passwordPolicy->validatedHash($password, User::passwordOwner($firstName, $lastName, $email, $hasUsername ? $username : $user->username));

        // Under the user lock, refused once the account's erasure began (#220): a webhook queued
        // after the outbound step would keep the person's email past the erasure.
        DB::transaction(function () use ($user, $firstName, $lastName, $email, $passwordHash, $timezone, $username, $hasUsername, $actor): void {
            app(ErasureOrchestratorService::class)->lockLiveUser($user);
            $storedEmail = User::query()->useWritePdo()->whereKey($user->id)->value('email');

            $user->forceFill([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $email,
            ]);

            if ($hasUsername) {
                $user->username = $username;
            }

            // Whoever makes the change: apps trust the `email_verified` claim of the new address.
            $requiresVerification = $storedEmail !== $user->email;

            if ($requiresVerification) {
                $user->email_verified_at = null;
            }

            if ($timezone !== null) {
                $user->timezone = $timezone;
            }

            $didChangePassword = $passwordHash !== null;

            if ($didChangePassword) {
                $user->password = $passwordHash;
            }

            $user->save();

            if ($requiresVerification) {
                DB::afterCommit(function () use ($storedEmail, $user): void {
                    // The old address hears of it, as after a change in the profile: a takeover shows.
                    rescue(fn () => Notification::route('mail', $storedEmail)
                        ->notify((new AccountEmailChangedNotification)->locale($user->preferredLocale() ?? app()->getLocale())));
                    rescue(fn () => $user->sendEmailVerificationNotification());
                });
            }

            if ($didChangePassword) {
                $this->revokeOnPasswordChangeAction->execute($user, actor: $actor);
            }

            $this->webhookDispatcher->dispatch(WebhookEventEnum::UserUpdated, [
                'id' => $user->subject,
                'email' => $user->email,
                'name' => $user->name,
            ]);
        });

        return $user;
    }
}
