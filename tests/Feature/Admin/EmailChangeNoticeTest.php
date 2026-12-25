<?php

declare(strict_types=1);

use App\Enums\ApiKeyScopeEnum;
use App\Models\User;
use App\Notifications\AccountEmailChangedNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

beforeEach(function (): void {
    syncPermissions();
    $this->withIdentityConfirmationFixture();
    Notification::fake();
    $this->user = User::factory()->create(['email' => 'old@example.test', 'locale' => 'it']);
});

function assertOldAddressNoticed(): void
{
    Notification::assertSentOnDemand(
        AccountEmailChangedNotification::class,
        fn (AccountEmailChangedNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['mail'] === 'old@example.test'
            && $notification->locale === 'it',
    );
    Notification::assertSentOnDemandTimes(AccountEmailChangedNotification::class, 1);
}

it('tells the previous address when an admin changes a sign-in email', function (): void {
    $this->actingAs(User::factory()->instanceAdmin()->create())
        ->put(route('admin.users.update', $this->user), ['first_name' => 'Grace', 'last_name' => 'Hopper', 'email' => 'new@example.test', 'password' => ''])
        ->assertRedirect(route('admin.users.index'));

    assertOldAddressNoticed();
});

it('tells the previous address when the Admin API changes a sign-in email', function (): void {
    ['plain' => $plain] = adminApiKey([ApiKeyScopeEnum::UsersWrite->value]);

    $this->withToken($plain)
        ->patchJson('/api/v1/users/'.$this->user->subject, ['first_name' => 'Grace', 'email' => 'new@example.test'])
        ->assertOk();

    assertOldAddressNoticed();
});

it('sends no notice when the email stays the same', function (): void {
    $this->actingAs(User::factory()->instanceAdmin()->create())
        ->put(route('admin.users.update', $this->user), ['first_name' => 'Grace', 'last_name' => 'Hopper', 'email' => 'old@example.test', 'password' => ''])
        ->assertRedirect(route('admin.users.index'));

    Notification::assertSentOnDemandTimes(AccountEmailChangedNotification::class, 0);
});
