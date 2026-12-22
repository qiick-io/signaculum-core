<?php

declare(strict_types=1);

use App\Models\ApiKey;
use App\Models\User;

require_once __DIR__.'/BrowserSeedHelpers.php';

it('orders the settings navigation and opens the account API keys console', function (string $mode): void {
    $this->actingAs(instanceAdmin());
    $page = visitA11y(route('profile.edit', absolute: false), $mode);
    $browserPage = $page->page()->setViewportSize(390, 844);
    $navigation = $browserPage->getByRole('navigation', ['name' => 'Settings', 'exact' => true]);
    $navigation->waitFor();

    expect($navigation->getByRole('link')->allTextContents())->toBe([
        'Profile', 'Security', 'Sessions', 'Connected apps', 'API keys', 'General', 'Localization',
        'Authentication & Security', 'Mail', 'Appearance', 'Sidebar', 'Performance', 'Integrations',
        'Roles', 'Permissions', 'Jobs', 'System', 'Report a Bug',
    ])->and($navigation->getByRole('link', ['name' => 'Profile', 'exact' => true])->getAttribute('aria-current'))->toBe('page');
    $page->assertSee('Manage your account and settings.');

    $browserPage->getByLabel('Personal theme', true)->click();
    $browserPage->getByRole('option', ['name' => 'Dark', 'exact' => true])->click();
    $page->assertScript('() => document.documentElement.classList.contains("dark")', true);
    $navigation->getByRole('link', ['name' => 'Appearance', 'exact' => true])->click();
    $page->assertPathIs(route('appearance.edit', absolute: false))->assertNoJavaScriptErrors();
    $navigation->getByRole('link', ['name' => 'API keys', 'exact' => true])->click();
    $page->assertPathIs(route('settings.api-keys.index', absolute: false))->assertNoJavaScriptErrors();
    expect($navigation->getByRole('link', ['name' => 'API keys', 'exact' => true])->getAttribute('aria-current'))->toBe('page');

    $page = visitA11y(route('admin.api-keys.index', absolute: false), $mode);
    $page->assertPathIs(route('settings.api-keys.index', absolute: false))->assertSee('API keys');

    $this->actingAs(User::factory()->create());
    $page = visitA11y(route('profile.edit', absolute: false), $mode);
    $links = $page->page()->getByRole('navigation', ['name' => 'Settings', 'exact' => true])->getByRole('link');

    expect($links->allTextContents())->toBe(['Profile', 'Security', 'Sessions', 'Connected apps', 'Report a Bug']);
})->with(['light', 'dark']);

it('issues a key with localized expiry, shows its secret once and confirms revocation', function (string $mode, string $locale, string $dateFormat): void {
    $admin = instanceAdmin();
    $admin->forceFill(['locale' => $locale, 'timezone' => 'Europe/Rome'])->save();
    signInForBrowserConfirmation($admin);

    $path = route('settings.api-keys.index', absolute: false);
    $page = visitA11y($path, $mode);
    $browserPage = $page->page();
    $create = $browserPage->locator('[data-test="api-key-create-open"]');
    $create->click();

    $dialog = $browserPage->getByRole('dialog');
    $dialog->locator('#api-key-create-form-name')->fill('Browser integration');
    expect($dialog->locator('input[name="organisation_id"]')->count())->toBe(1);
    $writeLabel = $locale === 'de' ? 'Schreiben' : 'Write';
    $expiresPickerLabel = $locale === 'de'
        ? 'Datum für Läuft ab auswählen'
        : 'Choose date for Expires';
    // The first trigger is "Set all to"; pick the Users row so only users:write is granted.
    $permissions = $dialog->locator('[data-test="api-key-permissions"] [data-slot="select-trigger"][id$="-users"]');
    $permissions->scrollIntoViewIfNeeded();
    $permissions->click();
    $writeOption = $browserPage->getByRole('option', ['name' => $writeLabel, 'exact' => true]);
    $writeOption->waitFor();
    $writeOption->click();
    $writeDescription = __('create users', locale: $locale);
    $dialog->getByRole('status')->getByText($writeDescription)->first()->waitFor();

    $calendar = $dialog->getByRole('button', ['name' => $expiresPickerLabel]);
    $calendar->press('Enter');
    $browserPage->getByRole('grid')->waitFor();
    $browserPage->locator(':focus')->press('Escape');
    $calendar->waitFor();

    $expiry = now()->tz('Europe/Rome')->addDays(3)->setTime(14, 25);
    $expiryInput = $dialog->locator('input[type="text"][required]')->last();
    $submit = $dialog->locator('button[form="api-key-create-form"]');
    $expiryInput->fill('invalid');
    $submit->click();
    $dialog->locator('input[aria-invalid="true"]')->waitFor();
    $expiryInput->fill(now()->tz('Europe/Rome')->addDays(366)->setTime(14, 25)->format($dateFormat));
    $submit->click();
    $dialog->locator('input[aria-invalid="true"]')->waitFor();
    expect(ApiKey::query()->where('name', 'Browser integration')->exists())->toBeFalse();
    $expiryInput->fill($expiry->format($dateFormat));
    $submit->click();
    confirmBrowserIdentity($page);

    $secret = $browserPage->locator('[data-test="api-key-secret-value"]');
    $secret->waitFor();
    $plainTextKey = $secret->inputValue();
    $done = $browserPage->locator('[data-test="api-key-secret-done"]');
    expect($plainTextKey)->not->toBeEmpty()
        ->and($done->isDisabled())->toBeTrue();
    $secret->press('Escape');
    expect($secret->isVisible())->toBeTrue();

    $browserPage->locator('[data-test="api-key-secret-acknowledge"]')->click();
    $done->click();
    $secret->waitFor(['state' => 'detached']);
    $key = ApiKey::query()->where('name', 'Browser integration')->sole();
    expect($key->scopes)->toBe(['users:write'])
        ->and($key->expires_at->toDateTimeString())->toBe($expiry->utc()->toDateTimeString());
    $browserPage->getByRole('row')->getByText('users: write', true)->first()->waitFor();
    $browserPage->getByText('Browser integration', true)->click();
    $details = $browserPage->locator('[data-test="api-key-detail-drawer"]');
    $details->getByText($writeDescription)->first()->waitFor();
    $browserPage->locator(':focus')->press('Escape');
    $details->waitFor(['state' => 'detached']);

    $browserPage->setViewportSize(390, 844);
    expect($browserPage->evaluate(<<<'JS'
        () => {
            const panel = document.querySelector('[data-slot="table-panel-scroll"]');
            const name = panel?.querySelector('td[data-pinned="left"]');
            const actions = panel?.querySelector('td[data-pinned="right"]');

            if (!panel || !name || !actions) {
                return false;
            }

            const left = name.getBoundingClientRect().left;
            const right = actions.getBoundingClientRect().right;
            panel.scrollLeft = panel.scrollWidth;

            return panel.scrollLeft > 0
                && Math.abs(name.getBoundingClientRect().left - left) < 1
                && Math.abs(actions.getBoundingClientRect().right - right) < 1
                && document.documentElement.scrollWidth === window.innerWidth;
        }
        JS))->toBeTrue();

    $browserPage->locator('[data-test="api-key-rotate"]')->click();
    confirmBrowserIdentity($page);
    $secret->waitFor();
    expect(hash('sha256', $secret->inputValue()))->not->toBe(hash('sha256', $plainTextKey));
    $browserPage->locator('[data-test="api-key-secret-acknowledge"]')->click();
    $done->click();
    $secret->waitFor(['state' => 'detached']);

    $revoke = $browserPage->locator('[data-test="api-key-revoke"]');
    $revoke->click();
    $confirmation = $browserPage->getByRole('alertdialog');
    $confirmation->waitFor();
    $browserPage->locator(':focus')->press('Escape');
    $confirmation->waitFor(['state' => 'detached']);
    expect($key->fresh()->isRevoked())->toBeFalse();

    $revoke->click();
    $confirmation->locator('button')->last()->click();
    $revoke->waitFor(['state' => 'detached']);
    $confirmation->waitFor(['state' => 'detached']);
    expect($key->fresh()->isRevoked())->toBeTrue()
        ->and($key->fresh()->expires_at->toDateTimeString())->toBe($expiry->utc()->toDateTimeString());
    $page->assertSee('Browser integration')->assertNoJavaScriptErrors();
    visitA11y($path, $mode)->assertNotPresent('[data-test="api-key-secret-dialog"]');
})->with([
    ['light', 'en', 'm/d/Y H:i'],
    ['dark', 'de', 'd.m.Y H:i'],
]);
