<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Fortify\Features;

require_once __DIR__.'/BrowserSeedHelpers.php';

it('shows the passkeys empty state and register controls in light and dark', function (string $scheme): void {
    $this->skipUnlessFortifyHas(Features::passkeys());

    Features::passkeys([
        'confirmPassword' => true,
    ]);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()]);

    $pending = visit(route('security.edit', absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();

    $page->assertSee('Passkeys')
        ->assertSee('No passkeys yet')
        ->assertSee('Add passkey')
        ->assertSee('Passkey name')
        ->assertPresent('[data-test="passkeys-section"]')
        ->assertPresent('#passkeys')
        ->assertPresent('[data-test="passkey-name-input"]')
        ->assertPresent('[data-test="add-passkey-button"]')
        ->assertDisabled('[data-test="add-passkey-button"]')
        ->fill('[data-test="passkey-name-input"]', '   ')
        ->assertDisabled('[data-test="add-passkey-button"]')
        ->fill('[data-test="passkey-name-input"]', 'Laptop')
        ->assertEnabled('[data-test="add-passkey-button"]')
        ->fill('[data-test="passkey-name-input"]', '')
        ->assertDisabled('[data-test="add-passkey-button"]')
        ->assertNoJavaScriptErrors();

    $isDarkClass = $page->script(
        "() => document.documentElement.classList.contains('dark')",
    );
    expect($isDarkClass)->toBe($scheme === 'dark');

    $descriptionCount = $page->script(<<<'JS'
        () => {
            const section = document.querySelector('[data-test="passkeys-section"]');
            if (!section) {
                return -1;
            }

            const needle = 'Sign in without a password using a device passkey. A passkey also counts as a second factor.';
            return Array.from(section.querySelectorAll('p, h2')).filter(
                (node) => (node.textContent ?? '').includes(needle),
            ).length;
        }
    JS);

    expect($descriptionCount)->toBe(1);
})->with(['light', 'dark']);

it('offers recovery codes for a passkey-only account and asks for its passkey', function (): void {
    $user = User::factory()->create();
    $user->passkeys()->create([
        'name' => 'Browser Test Key',
        'credential_id' => 'passkey-only-key',
        'credential' => ['aaguid' => '00000000-0000-0000-0000-000000000000', 'transports' => ['usb']],
    ]);
    signInForBrowserConfirmation($user, hasConfirmedPassword: true);

    $page = visit(route('security.edit', absolute: false));
    $browser = $page->page();
    $browser->getByRole('button', ['name' => 'View recovery codes', 'exact' => true])->click();
    $dialog = $browser->getByRole('alertdialog');
    // The shared dialog names its only method and starts it with Continue.
    $dialog->getByText('Confirm with the passkey on this device.')->waitFor();
    $dialog->getByRole('button', ['name' => 'Continue', 'exact' => true])->waitFor();

    expect($dialog->locator('input[autocomplete="current-password"]')->count())->toBe(0);
    $page->assertNoJavaScriptErrors();
});

it('cancels passkey deletion without removing the credential in light and dark', function (string $scheme): void {
    $this->skipUnlessFortifyHas(Features::passkeys());

    Features::passkeys([
        'confirmPassword' => true,
    ]);

    $user = User::factory()->create();
    $user->passkeys()->create([
        'name' => 'Browser Test Key',
        'credential_id' => 'cred-browser-'.uniqid(),
        'credential' => [
            'publicKeyCredentialId' => 'cred-browser',
            'aaguid' => '00000000-0000-0000-0000-000000000000',
        ],
    ]);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()]);

    $pending = visit(route('security.edit', absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();

    $page->assertSee('Browser Test Key')
        ->assertPresent('[data-test="delete-passkey-button"]')
        ->click('[data-test="delete-passkey-button"]')
        ->assertPresent('[role="alertdialog"]')
        ->assertSee('Remove the "Browser Test Key" passkey?')
        ->click('[role="alertdialog"] button:has-text("Cancel")')
        ->assertMissing('[role="alertdialog"]')
        ->assertSee('Browser Test Key')
        ->assertNoJavaScriptErrors();

    $focusedIsDelete = $page->script(<<<'JS'
        () => {
            const active = document.activeElement;
            return Boolean(
                active
                && active.matches('[data-test="delete-passkey-button"]'),
            );
        }
    JS);

    expect($focusedIsDelete)->toBeTrue();
    expect($user->fresh()->passkeys()->count())->toBe(1);
})->with(['light', 'dark']);
