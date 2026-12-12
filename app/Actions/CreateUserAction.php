<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\WebhookEventEnum;
use App\Models\User;
use App\Services\WebhookDispatcherService;
use Illuminate\Validation\ValidationException;
use Qiick\Access\Passwords\PasswordPolicyService;
use SensitiveParameter;

/**
 * Creates an IdP user from the admin drawer. The email counts as verified because an
 * instance admin created the account. New users start active; deactivation is a later action.
 *
 * Every caller (drawer, API, setup, console) validates the password too; the action hashes it
 * through the shared policy so the `hashed` cast never stores a caller's value as it is.
 *
 * Side effects: queues `user.created` webhooks when endpoints are subscribed.
 */
final class CreateUserAction
{
    public function __construct(
        private readonly WebhookDispatcherService $webhookDispatcher,
        private readonly PasswordPolicyService $passwordPolicy,
    ) {}

    /**
     * @throws ValidationException when the password breaks the policy
     */
    public function execute(string $firstName, ?string $lastName, string $email, #[SensitiveParameter] string $password, ?string $username = null): User
    {
        $user = (new User)->forceFill([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $email,
            'username' => $username,
            'password' => $this->passwordPolicy->validatedHash($password, User::passwordOwner($firstName, $lastName, $email, $username)),
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $user->save();

        $this->webhookDispatcher->dispatch(WebhookEventEnum::UserCreated, [
            'id' => $user->subject,
            'email' => $user->email,
            'name' => $user->name,
        ]);

        return $user;
    }
}
