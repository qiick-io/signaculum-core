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
 * Creates an active IdP user whose address still needs mailbox verification.
 *
 * Every caller (drawer, API, setup, console) validates the password too; the action hashes it
 * through the shared policy so the `hashed` cast never stores a caller's value as it is.
 *
 * Side effects: sends a verification link after commit and queues `user.created` webhooks.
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
        ]);
        $user->save();

        $this->webhookDispatcher->dispatch(WebhookEventEnum::UserCreated, [
            'id' => $user->subject,
            'email' => $user->email,
            'name' => $user->name,
        ]);

        $user->getConnection()->afterCommit(fn () => rescue(fn () => $user->sendEmailVerificationNotification()));

        return $user;
    }
}
