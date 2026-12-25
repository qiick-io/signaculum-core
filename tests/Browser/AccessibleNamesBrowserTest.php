<?php

declare(strict_types=1);

use App\Models\User;

require_once __DIR__.'/BrowserSeedHelpers.php';

it('names the code and recovery code fields of the two-factor challenge', function (): void {
    $user = User::factory()->create([
        'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code'])),
        'two_factor_confirmed_at' => now(),
    ]);

    $page = visit('/login')
        ->fill('email', $user->email)
        ->fill('password', 'password')
        ->press('[data-test="login-button"]')
        ->assertSee('Enter the authentication code')
        ->assertAttribute('input[name="code"]', 'aria-label', 'Authentication code')
        ->assertNoAccessibilityIssues(1);

    $page->click('button:has-text("login using a recovery code")')
        ->assertSee('emergency recovery codes')
        ->assertAttribute('input[name="recovery_code"]', 'aria-label', 'Recovery code')
        ->assertNoAccessibilityIssues(1);
});

it('keeps every text of the password confirmation page inside a landmark', function (): void {
    $this->actingAs(User::factory()->create());

    visit('/user/confirm-password')
        ->assertPresent('#main-content')
        ->assertNoAccessibilityIssues(2);
});

it('has one main heading and named table columns on the activity log and settings pages', function (string $path): void {
    syncPermissions();
    $this->actingAs(instanceAdmin());

    visit($path)
        ->assertPresent('#main-content')
        ->assertScript('() => document.querySelectorAll("h1").length', 1)
        ->assertScript('() => Array.from(document.querySelectorAll("th")).every((header) => header.textContent.trim() !== "")', true)
        ->assertNoAccessibilityIssues(1);
})->with([
    '/admin/activity-logs', '/admin/agents', '/settings/roles', '/settings/permissions', '/settings/integrations',
    '/settings/performance', '/settings/sidebar',
]);
