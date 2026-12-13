<?php

declare(strict_types=1);

use App\Enums\ActivityEventEnum;
use App\Notifications\SecondFactorChangedNotification;
use Illuminate\Support\Str;

require_once __DIR__.'/BrowserSeedHelpers.php';

/**
 * Notification centre Wave 2: unknown types never show raw server copy, and
 * external links are refused so the drawer cannot become an open redirect.
 */
it('renders unknown types with the generic title and refuses external links', function (string $mode): void {
    $admin = instanceAdmin();
    $this->actingAs($admin);
    $admin->notifications()->create([
        'id' => (string) Str::uuid(),
        'type' => 'App\\Notifications\\DoesNotExistNotification',
        'data' => [
            'title' => 'Raw title must not appear',
            'body' => 'Raw body must not appear',
            'url' => 'https://evil.example/phish',
        ],
        'read_at' => null,
    ]);

    visitA11y(route('dashboard', absolute: false), $mode)
        ->click('[data-test="notifications-bell"]')
        ->assertSee('Notification')
        ->assertDontSee('Raw title must not appear')
        ->assertDontSee('Raw body must not appear')
        ->assertDontSee('evil.example')
        ->assertNotPresent('[data-test="notifications-item"] a')
        ->assertPresent('[data-test="notifications-item"]')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('renders a typed second-factor change with client-localised copy', function (string $mode): void {
    $admin = instanceAdmin();
    $this->actingAs($admin);
    $admin->notifyNow(new SecondFactorChangedNotification(ActivityEventEnum::TwoFactorConfirmed));

    visitA11y(route('dashboard', absolute: false), $mode)
        ->click('[data-test="notifications-bell"]')
        ->assertSee('A sign-in factor of your Signaculum account changed')
        ->assertSee('An authenticator app was confirmed as a second factor.')
        ->assertPresent('[data-test="notifications-item"] a')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
