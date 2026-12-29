<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Data\ApiKeyData;
use App\Enums\ActivityEventEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Models\User;
use App\Notifications\ApiKeyExpiringNotification;
use App\Notifications\SecondFactorChangedNotification;
use App\Services\UserNotificationsService;
use Carbon\CarbonImmutable;

test('a signed-in user can list and mark notifications', function () {
    $user = User::factory()->instanceAdmin()->create();
    $user->notifyNow(new SecondFactorChangedNotification(ActivityEventEnum::TwoFactorConfirmed));

    $this->actingAs($user)
        ->getJson(route('notifications.index'))
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.data.change', ActivityEventEnum::TwoFactorConfirmed->value)
        ->assertJsonPath('data.0.data.url', route('security.edit'))
        ->assertJsonMissingPath('data.0.data.title')
        ->assertJsonMissingPath('data.0.data.body');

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

test('notifications with tied timestamps are ordered by descending id across pages', function () {
    $this->freezeSecond();
    $user = User::factory()->instanceAdmin()->create();
    $pageSize = UserNotificationsService::PER_PAGE;
    $notificationIds = [];

    foreach (range(1, $pageSize + 1) as $sequence) {
        $notification = new SecondFactorChangedNotification(ActivityEventEnum::TwoFactorConfirmed);
        $notification->id = sprintf('00000000-0000-4000-8000-%012d', $sequence);
        $user->notifyNow($notification);
        $notificationIds[] = $notification->id;
    }

    $expectedOrder = array_reverse($notificationIds);

    $this->actingAs($user)
        ->getJson(route('notifications.index', ['page' => 1]))
        ->assertOk()
        ->assertJsonPath('data.*.id', array_slice($expectedOrder, 0, $pageSize));

    $this->getJson(route('notifications.index', ['page' => 2]))
        ->assertOk()
        ->assertJsonPath('data.*.id', array_slice($expectedOrder, $pageSize));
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

test('an API key expiry notification stores typed fields without server copy', function () {
    $this->freezeSecond();
    $user = User::factory()->instanceAdmin()->create();
    $expiresAt = CarbonImmutable::now('UTC')->addDays(6);
    $issuedApiKey = app(CreateApiKeyAction::class)->execute(
        $user,
        new ApiKeyData('Nightly sync', [ApiKeyScopeEnum::UsersRead->value], expiresAt: $expiresAt),
    );

    $user->notifyNow(new ApiKeyExpiringNotification(
        $issuedApiKey->apiKey->public_id,
        $expiresAt->toDateTimeImmutable(),
    ));

    $this->actingAs($user)
        ->getJson(route('notifications.index'))
        ->assertOk()
        ->assertJsonPath('data.0.data.name', 'Nightly sync')
        ->assertJsonPath('data.0.data.prefix', $issuedApiKey->apiKey->key_prefix)
        ->assertJsonPath('data.0.data.expires_at', $expiresAt->format(DATE_ATOM))
        ->assertJsonMissingPath('data.0.data.title')
        ->assertJsonMissingPath('data.0.data.body')
        ->assertJsonMissingPath('data.0.data.date');
});
