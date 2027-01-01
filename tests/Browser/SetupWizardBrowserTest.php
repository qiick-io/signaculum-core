<?php

declare(strict_types=1);

use App\Models\Organisation;
use App\Models\User;
use App\Services\SetupTokenService;

it('reveals the first-owner form only for a valid fragment and completes setup', function (string $scheme): void {
    config(['app.name' => 'Instance Studio']);
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
    syncPermissions();

    $pending = visit(route('setup.show', absolute: false));
    $page = ($scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())
        ->assertSee('php artisan signaculum:setup-link')
        ->assertMissing('#organisation_name');

    $page->script('window.location.hash = "token=invalid"');
    $page->assertSee('This setup link is invalid or has expired.')
        ->assertMissing('#organisation_name');

    $token = app(SetupTokenService::class)->issue();
    // Pest's test server rewrites visit URLs without fragments. Paste the fragment in the active tab.
    $page->script('window.location.hash = '.json_encode('token='.$token, JSON_THROW_ON_ERROR));
    $page->assertSee('Organisation name (optional)')
        ->assertFragmentIs('')
        ->assertValue('organisation_name', 'Instance Studio')
        ->fill('organisation_name', 'First Studio')
        ->type('first_name', 'Ada')
        ->type('email', 'ada@example.test')
        ->type('password', 'A-random-Password42!')
        ->type('password_confirmation', 'A-random-Password42!')
        ->press('Create organisation and owner')
        ->waitForText('Resend verification email')
        ->assertPathIs(route('verification.notice', absolute: false))
        ->assertNoJavaScriptErrors();

    $owner = User::query()->sole();
    expect($owner->email)->toBe('ada@example.test')
        ->and($owner->hasVerifiedEmail())->toBeFalse()
        ->and(Organisation::query()->sole()->name)->toBe('First Studio');
})->with(['light', 'dark']);
