<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\WebhookEventEnum;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;
use App\Services\ErasureOrchestratorService;
use App\Services\WebhookDispatcherService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Qiick\Access\Passwords\PasswordPolicyService;
use SensitiveParameter;

/**
 * Updates an IdP user's name and email from the admin drawer. A null password keeps the
 * current hash. Activation and instance-admin flags are separate actions.
 * LDAP-sourced users cannot receive a local password (#187).
 *
 * Side effects: queues `user.updated` webhooks when endpoints are subscribed. Setting a
 * new password also revokes OAuth grants and ends every browser / OIDC session (#163).
 */
final class UpdateUserAction
{
    public function __construct(
        private readonly WebhookDispatcherService $webhookDispatcher,
        private readonly RevokeOnPasswordChangeAction $revokeOnPasswordChangeAction,
        private readonly PasswordPolicyService $passwordPolicy,
        private readonly OrganisationPerimeterService $perimeter,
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
    ): User {
        if ($user->isLdapSourced() && $password !== null) {
            throw ValidationException::withMessages([
                'password' => __('This account\'s password is managed by the directory. Contact your administrator.'),
            ]);
        }

        // Every caller (drawer, API) validates too; the action hashes explicitly so the `hashed`
        // cast never stores a caller's value as it is.
        $passwordHash = $password === null ? null : $this->passwordPolicy->validatedHash($password, User::passwordOwner($firstName, $lastName, $email, $hasUsername ? $username : $user->username));
        $actor = Auth::user();
        $shouldVerifyEmail = $actor instanceof User && ! $this->perimeter->hasInstanceAccess($actor);

        // Under the user lock, refused once the account's erasure began (#220): a webhook queued
        // after the outbound step would keep the person's email past the erasure.
        DB::transaction(function () use ($user, $firstName, $lastName, $email, $passwordHash, $timezone, $username, $hasUsername, $shouldVerifyEmail): void {
            app(ErasureOrchestratorService::class)->lockLiveUser($user);
            $requiresVerification = $shouldVerifyEmail
                && User::query()->useWritePdo()->whereKey($user->id)->value('email') !== $email;

            $user->forceFill([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $email,
            ]);

            if ($hasUsername) {
                $user->username = $username;
            }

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
                DB::afterCommit(fn () => $user->sendEmailVerificationNotification());
            }

            if ($didChangePassword) {
                $this->revokeOnPasswordChangeAction->execute($user);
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
