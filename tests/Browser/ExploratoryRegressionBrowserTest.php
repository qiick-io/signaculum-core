<?php

declare(strict_types=1);

use App\Models\User;
use App\Policies\DynamicClientRegistrationPolicy;

require_once __DIR__.'/BrowserSeedHelpers.php';

it('opens an organisation members list from the row and keeps Edit in the actions menu', function (string $mode): void {
    $owner = User::factory()->create(['locale' => 'en']);
    $organisation = createOrganisationWithOwner($owner, ['name' => 'Acme workspace']);
    $this->actingAs($owner);
    $index = route('organisations.index', absolute: false);
    $members = route('organisations.show', $organisation, false);

    $page = visitA11y($index, $mode);
    $page->keys('tbody a[href="'.$members.'"]', 'Enter')
        ->assertPathIs($members)
        ->click('nav[aria-label="Breadcrumb"] a[href="'.$index.'"]')
        ->keys('tbody button[aria-label="More actions"]', 'Enter')
        ->keys('[role="menuitem"]:has-text("Edit")', 'Enter')
        ->assertPathIs(route('organisations.settings', $organisation, false))
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('shows product navigation and names the account control for admins and members', function (string $mode) {
    $admin = instanceAdmin();

    foreach ([$admin, User::factory()->create()] as $user) {
        $this->actingAs($user);

        $page = visitA11y('/dashboard', $mode)
            ->assertDontSeeLink('Repository')
            ->assertDontSeeLink('Documentation');

        $accountMenu = $page->page()->getByRole('button', [
            'name' => 'Account menu for '.$user->name,
            'exact' => true,
        ]);
        expect($accountMenu->isVisible())->toBeTrue();

        if ($user->is($admin)) {
            $page->assertSeeLink('Agents');
        } else {
            $page->assertDontSeeLink('Agents');
        }

        $page->click('[data-slot="sidebar-trigger"]')
            ->assertAttribute('[data-slot="sidebar-trigger"]', 'aria-expanded', 'false');
        expect($accountMenu->isVisible())->toBeTrue();
    }
})->with(['light', 'dark']);

it('uses a closed mobile navigation drawer and returns focus to its toggle', function (string $mode) {
    $this->actingAs(instanceAdmin());
    $page = visitA11y('/admin/users', $mode);
    $browserPage = $page->page()->setViewportSize(390, 844);

    $browserPage->locator('[data-slot="sidebar"]')->waitFor(['state' => 'detached']);
    $page->assertNotPresent('[data-slot="sidebar"]')
        ->assertAttribute('[data-slot="sidebar-trigger"]', 'aria-expanded', 'false');

    $toggle = $browserPage->getByRole('button', ['name' => 'Toggle sidebar', 'exact' => true]);
    $toggle->press('Enter');

    $drawer = $browserPage->getByRole('dialog', ['name' => 'Main navigation', 'exact' => true]);
    $drawer->waitFor();
    expect($drawer->getByRole('link', ['name' => 'Users', 'exact' => true])->isVisible())->toBeTrue();

    $focusedToggle = $browserPage->locator('[data-slot="sidebar-trigger"]:focus');
    $drawer->getByRole('button', ['name' => 'Close', 'exact' => true])->click();
    $focusedToggle->waitFor();
    $page->assertNotPresent('[data-mobile="true"]');

    $toggle->press('Enter');
    $drawer->waitFor();
    $drawer->getByRole('link', ['name' => 'Users', 'exact' => true])->press('Escape');
    $focusedToggle->waitFor();
    $page->assertNotPresent('[data-mobile="true"]');

    $toggle->press('Enter');
    $drawer->getByRole('link', ['name' => 'Applications', 'exact' => true])->click();
    $page->assertPathIs('/admin/applications');
    $browserPage->locator('[data-mobile="true"]')->waitFor(['state' => 'detached']);
    $page->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('filters applications by registration origin and clears the filter', function (string $mode) {
    $this->actingAs(instanceAdmin());
    config(['oidc.registration.initial_access_token_hash' => hash('sha256', 'browser-fixture')]);
    $origin = app(DynamicClientRegistrationPolicy::class)->initialAccessTokenId();
    $application = createOidcClient();
    $application->forceFill(['name' => 'Dynamically registered application'])->save();
    $application->dynamicRegistration()->forceCreate(['initial_access_token_id' => $origin]);
    createOidcClient();

    $page = visitA11y('/admin/applications', $mode);
    $browserPage = $page->page();
    $browserPage->getByRole('button', ['name' => 'Filters', 'exact' => true])->press('Enter');
    $browserPage->getByRole('option', ['name' => 'Registration origin', 'exact' => true])->press('Enter');
    $browserPage->getByRole('option', [
        'name' => 'Current initial access token ('.substr($origin, 0, 16).')',
        'exact' => true,
    ])->press('Enter');

    $browserPage->getByText('Example app', exact: true)->waitFor(['state' => 'detached']);
    $page->assertSee('Dynamically registered application')
        ->assertQueryStringHas('registration_origin', $origin);

    $browserPage->getByRole('button', [
        'name' => 'Remove filter Registration origin: Current initial access token ('.substr($origin, 0, 16).')',
        'exact' => true,
    ])->press('Enter');
    $page->assertSee('Example app')->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('shows the current page and total pages on the narrow users list', function (string $mode, string $locale, string $label) {
    $admin = instanceAdmin();
    $admin->forceFill(['locale' => $locale])->save();
    $this->actingAs($admin);
    User::factory()->count(20)->create();

    $page = visitA11y('/admin/users?page=2', $mode);
    $page->page()->setViewportSize(390, 844);

    $page->assertSee($label)->assertDontSee('common.pageOf');
})->with([
    ['light', 'en', 'Page 2 of 2'],
    ['dark', 'de', 'Seite 2 von 2'],
    ['dark', 'it', 'Pagina 2 di 2'],
]);

it('names each theme preset by its title without the preview swatches', function (string $mode) {
    $this->actingAs(instanceAdmin());
    $page = visitA11y('/settings/appearance', $mode);
    $group = $page->page()->getByRole('radiogroup', ['name' => 'Theme preset', 'exact' => true]);
    $presetNames = ['Ciclamino (default)', 'Indaco', 'Ametista', 'Ardesia'];

    expect($group->getByRole('radio')->count())->toBe(count($presetNames));

    foreach ($presetNames as $presetName) {
        expect($group->getByRole('radio', ['name' => $presetName, 'exact' => true])->isVisible())->toBeTrue();
    }
})->with(['light', 'dark']);

it('skips the login branding and tabs into the sign-in controls', function (string $mode) {
    $page = visitA11y('/login', $mode)->assertPresent('#email');
    $browserPage = $page->page();

    $browserPage->locator('body')->press('Tab');
    $page->assertSeeIn('a[href="#main-content"]:focus', 'Skip to content');
    $browserPage->locator(':focus')->press('Enter');
    $page->assertPresent('main#main-content:focus');
    $browserPage->locator(':focus')->press('Tab');

    expect($browserPage->locator('#main-content button:focus')->textContent())->toContain('Sign in with a passkey');
})->with(['light', 'dark']);

it('announces rejected credentials and associates the alert with the email field', function (string $mode) {
    $user = User::factory()->create();
    $page = visitA11y('/login', $mode)
        ->assertAttribute('#email', 'aria-invalid', 'false')
        ->assertAttributeMissing('#email', 'aria-describedby')
        ->fill('#email', $user->email)
        ->fill('#password', 'not-the-user-password')
        ->click('[data-test="login-button"]')
        ->assertSee('These credentials do not match our records.')
        ->assertAttribute('#email', 'aria-invalid', 'true')
        ->assertAttribute('#email', 'aria-describedby', 'login-email-error');

    $page->assertSeeIn('#login-email-error[role="alert"]', 'These credentials do not match our records.');
})->with(['light', 'dark']);

it('starts the profile trail at a linked Settings crumb', function (string $mode): void {
    $this->actingAs(User::factory()->create(['locale' => 'en']));
    $profile = route('profile.edit', absolute: false);

    visitA11y($profile, $mode)
        ->assertSeeIn('nav[aria-label="Breadcrumb"] li:first-child a[href="'.$profile.'"]', 'Settings')
        ->assertSeeIn('nav[aria-label="Breadcrumb"] [aria-current="page"]', 'Profile')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
