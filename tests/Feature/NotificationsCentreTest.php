<?php

declare(strict_types=1);

use App\Enums\ActivityEventEnum;
use App\Models\User;
use App\Notifications\SecondFactorChangedNotification;

test('a signed-in user can list and mark notifications', function () {
    $user = User::factory()->instanceAdmin()->create();
    $user->notifyNow(new SecondFactorChangedNotification(ActivityEventEnum::TwoFactorConfirmed));

    $this->actingAs($user)
        ->getJson(route('notifications.index'))
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.data.url', route('security.edit'));

    $this->actingAs($user)
        ->getJson(route('notifications.unread-count'))
        ->assertOk()
        ->assertJsonPath('count', 1);

    $id = (string) $user->notifications()->firstOrFail()->id;

    $this->actingAs($user)
        ->postJson(route('notifications.read'), ['ids' => [$id]])
        ->assertOk()
        ->assertJsonPath('unread_count', 0);

    $this->actingAs($user)
        ->postJson(route('notifications.unread'), ['ids' => [$id]])
        ->assertOk()
        ->assertJsonPath('unread_count', 1);
});

test('a signed-in user can mark every unread notification read', function () {
    $user = User::factory()->instanceAdmin()->create();
    $user->notifyNow(new SecondFactorChangedNotification(ActivityEventEnum::TwoFactorConfirmed));
    $user->notifyNow(new SecondFactorChangedNotification(ActivityEventEnum::TwoFactorDisabled));

    $this->actingAs($user)
        ->postJson(route('notifications.read'), ['all' => true])
        ->assertOk()
        ->assertJsonPath('unread_count', 0);

    expect($user->unreadNotifications()->count())->toBe(0);
});

test('guests cannot open the notifications endpoints', function () {
    $this->getJson(route('notifications.index'))->assertUnauthorized();
});
