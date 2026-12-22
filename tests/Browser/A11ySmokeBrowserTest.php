<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;
use Pest\Browser\Support\Selector;

require_once __DIR__.'/BrowserSeedHelpers.php';

/**
 * Axe smoke for the known-issue routes (#357): fails on critical or serious
 * violations (`assertNoAccessibilityIssues(1)`) in light and dark, with keyboard
 * and accessible-name assertions for KI-01–KI-05. Runs in the Accessibility CI
 * job, not in `php artisan test`.
 */
beforeEach(function (): void {
    syncPermissions();
});

it('has no critical or serious axe issues on login in light, dark and high contrast', function () {
    foreach (['light', 'dark', 'high-contrast'] as $mode) {
        $page = visitA11y('/login', $mode)
            ->assertPresent('#main-content')
            ->assertSee('Skip to content')
            ->assertNoAccessibilityIssues(1);

        assertAxeCheckedColorContrast($page)->assertNoJavaScriptErrors();
    }
});

it('puts the skip link first in the login tab order', function () {
    $page = visit('/login')
        ->assertPresent('#email')
        ->assertScript('() => document.activeElement === document.body');

    $page->page()->locator('body')->press('Tab');

    $page->assertSeeIn('a[href="#main-content"]:focus', 'Skip to content');
});

it('has no critical or serious axe issues on email templates and exposes a named type switch', function () {
    $this->actingAs(instanceAdmin());

    foreach (['light', 'dark'] as $mode) {
        $page = visitA11y('/settings/mail', $mode)
            ->assertPresent('#main-content')
            ->assertAttribute(
                '[data-test="email-template-type"]',
                'aria-label',
                'Email type',
            )
            ->assertNoAccessibilityIssues(1);

        assertAxeCheckedColorContrast($page)->assertNoJavaScriptErrors();

        $page->assertAttribute('#email-template-type-verification', 'aria-checked', 'true');

        // Radix moves focus in a timer and checks the radio while the arrow key is held.
        $page->page()->locator('#email-template-type-verification')->press('ArrowRight', ['delay' => 100]);

        $page->assertPresent('#email-template-type-reset[role="radio"][aria-checked="true"]:focus')
            ->assertAttribute('[data-test="email-template-panel"]', 'aria-labelledby', 'email-template-type-reset')
            ->assertValue('#email-template-subject', 'Reset your password');

        $tabRoles = $page->script(<<<'JS'
            () => Array.from(document.querySelectorAll('[role="tab"]')).length
            JS);

        expect($tabRoles)->toBe(0);
    }
});

it('returns to the rejected mail template and focuses its subject', function (string $mode): void {
    signInForBrowserConfirmation(instanceAdmin());

    $page = visitA11y('/settings/mail', $mode)
        ->resize(390, 600)
        ->click('#email-template-type-reset')
        ->fill('#email-template-subject', str_repeat('x', 201))
        ->click('#email-template-type-verification')
        ->click('[data-test="instance-email-templates-save"]');
    confirmBrowserIdentity($page)
        ->assertAttribute('#email-template-type-reset', 'aria-checked', 'true')
        ->assertAttribute('#email-template-subject', 'aria-describedby', 'email-template-subject-error')
        ->assertPresent('#email-template-subject[aria-invalid="true"]:focus')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('names the light brand colour hex field on appearance', function () {
    $this->actingAs(instanceAdmin());

    foreach (['light', 'dark'] as $mode) {
        $page = visitA11y('/settings/appearance', $mode)
            ->assertPresent('#main-content')
            ->assertAttribute(
                'input[name="project_color"]',
                'aria-label',
                'Brand colour',
            )
            ->assertAttribute(
                'input[name="project_color_dark"]',
                'aria-label',
                'Brand colour (dark)',
            )
            ->assertNoAccessibilityIssues(1);

        assertAxeCheckedColorContrast($page)->assertNoJavaScriptErrors();
    }
});

it('has no critical or serious axe issues on the dashboard and names overflowing scroll content', function () {
    $this->actingAs(User::factory()->create());

    foreach (['light', 'dark'] as $mode) {
        $page = visitA11y('/dashboard', $mode)
            ->assertPresent('#main-content')
            ->assertPresent('[data-slot="page-layout-scroll"]')
            ->assertNoAccessibilityIssues(1);

        assertAxeCheckedColorContrast($page)->assertNoJavaScriptErrors();

        $scrollRegion = $page->script(<<<'JS'
            async () => {
                const region = document.querySelector('[data-slot="page-layout-scroll"]');
                if (!(region instanceof HTMLElement)) {
                    return null;
                }

                region.style.maxHeight = '40px';
                await new Promise(requestAnimationFrame);
                await new Promise(requestAnimationFrame);

                return {
                    ariaLabel: region.getAttribute('aria-label'),
                    role: region.getAttribute('role'),
                    tabIndex: region.tabIndex,
                    overflows: region.scrollHeight > region.clientHeight + 1,
                };
            }
            JS);

        expect($scrollRegion['overflows'])->toBeTrue()
            ->and($scrollRegion['role'])->toBe('region')
            ->and($scrollRegion['ariaLabel'])->toBe('Scrollable content')
            ->and($scrollRegion['tabIndex'])->toBe(0);
    }
});

it('has no critical or serious axe issues on organisations and returns focus after a destructive dialog', function () {
    $admin = instanceAdmin();
    signInForBrowserConfirmation($admin);
    $organisation = createOrganisationWithOwner($admin, [
        'name' => 'A11y Org',
        'slug' => 'a11y-org',
    ]);

    foreach (['light', 'dark'] as $mode) {
        $page = visitA11y('/organisations/'.$organisation->id.'/settings', $mode)
            ->assertPresent('#main-content')
            ->assertNoAccessibilityIssues(1);

        assertAxeCheckedColorContrast($page)->assertNoJavaScriptErrors();
    }

    $page = visitA11y('/organisations/'.$organisation->id.'/settings', 'light')
        ->assertPresent('#main-content')
        ->assertPresent('[data-test="organisation-delete"]');

    $page->click('[data-test="organisation-delete"]')
        ->assertPresent('[data-slot="alert-dialog-content"]');

    $page->keys('[data-slot="alert-dialog-content"]', 'Escape')
        ->assertMissing('[data-slot="alert-dialog-content"]');
    $page->page()->locator('button[data-test="organisation-delete"]:focus')->waitFor();
});

it('offers a saved recovery code when confirming a lost authenticator removal', function (): void {
    $account = User::factory()->withTwoFactor()->create();
    signInForBrowserConfirmation($account, hasConfirmedPassword: true);

    $page = visit(route('security.edit', absolute: false));
    $browser = $page->page();
    $browser->getByRole('button', ['name' => 'Disable 2FA', 'exact' => true])->click();
    $dialog = $browser->getByRole('alertdialog');
    $dialog->getByRole('button', ['name' => 'Use another method', 'exact' => true])->click();
    $dialog->getByRole('button', ['name' => 'Recovery code', 'exact' => true])->click();
    $dialog->getByRole('textbox', ['name' => 'Recovery code', 'exact' => true])->fill('recovery-code-1');
    $dialog->getByRole('button', ['name' => 'Confirm', 'exact' => true])->click();

    $page->assertVisible('#two-factor-setup-trigger')->assertNoJavaScriptErrors();
    expect($account->fresh()->hasEnabledTwoFactorAuthentication())->toBeFalse();
});

it('reopens two-factor setup with fresh credentials when another tab cleared it', function (string $mode): void {
    $user = User::factory()->create();
    signInForBrowserConfirmation($user, hasConfirmedPassword: true);
    $trigger = '#two-factor-setup-trigger';
    $setupKey = Selector::getByRoleSelector('textbox', ['name' => 'Authenticator setup key', 'exact' => true]);

    $page = visitA11y(route('security.edit', absolute: false), $mode)->keys($trigger, 'Enter');
    confirmBrowserIdentity($page)
        ->assertVisible($setupKey)
        ->assertVisible(Selector::getByRoleSelector('button', ['name' => 'Copy the secret', 'exact' => true]));
    $originalSecret = $user->refresh()->two_factor_secret;

    $page->keys(Selector::getByRoleSelector('button', ['name' => 'Continue', 'exact' => true]), 'Enter')
        ->assertVisible(Selector::getByRoleSelector('textbox', ['name' => 'Authentication code', 'exact' => true]))
        ->keys('#otp', 'Escape')
        ->assertMissing('[role="dialog"]')
        ->assertVisible($trigger.':focus')
        ->keys($trigger, 'Enter');
    confirmBrowserIdentity($page)
        ->assertValue($setupKey, Fortify::currentEncrypter()->decrypt($originalSecret))
        ->keys(':focus', 'Escape')
        ->assertMissing('[role="dialog"]');

    // This is the action Fortify runs when another Security visit clears pending setup.
    app(DisableTwoFactorAuthentication::class)($user->refresh());

    $page->keys($trigger, 'Enter');
    confirmBrowserIdentity($page)->assertVisible($setupKey);
    $newSecret = $user->refresh()->two_factor_secret;
    expect($newSecret)->not->toBeNull()->not->toBe($originalSecret);
    $page->assertValue($setupKey, Fortify::currentEncrypter()->decrypt($newSecret));
})->with(['light', 'dark']);

it('rejects mismatched setup credentials and ignores a late response after cancellation', function (): void {
    signInForBrowserConfirmation(User::factory()->create(), hasConfirmedPassword: true);
    $trigger = '#two-factor-setup-trigger';
    $setupKey = Selector::getByRoleSelector('textbox', ['name' => 'Authenticator setup key', 'exact' => true]);
    $page = visit(route('security.edit', absolute: false))->assertVisible($trigger);

    $page->script(<<<'JS'
        () => {
            const fetchFromServer = window.fetch.bind(window);
            window.setupReads = [];
            window.setupKeyRequests = 0;
            window.enableRequests = 0;
            document.addEventListener('inertia:start', ({ detail: { visit } }) => {
                if (visit.url.pathname === '/user/two-factor-authentication' && visit.method === 'post'
                    && visit.headers['X-Step-Up-Proof']) {
                    window.enableRequests += 1;
                }
            });
            window.fetch = async (input, options) => {
                const path = new URL(input.url ?? input, location.href).pathname;
                if (path === '/user/two-factor-qr-code' || path === '/user/two-factor-secret-key') {
                    window.setupReads.push(options.cache === 'no-store');
                }

                if (path !== '/user/two-factor-secret-key') {
                    return fetchFromServer(input, options);
                }

                const requestNumber = ++window.setupKeyRequests;
                if (requestNumber === 1) {
                    return new Promise((resolve) => {
                        window.releaseMismatchedKey = () => resolve(Response.json({ secretKey: 'replacement-setup-key' }));
                    });
                }

                const response = await fetchFromServer(input, options);
                if (requestNumber === 2) {
                    const payload = await response.json();
                    return new Promise((resolve) => {
                        window.heldSetupSignal = options.signal;
                        window.releaseSetupKey = async () => {
                            resolve({ ok: response.ok, status: response.status, json: async () => payload });
                            // Allow the awaiting code and any resulting React update to run.
                            await new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done)));
                        };
                    });
                }

                return response;
            };
        }
        JS);

    $page->keys($trigger, 'Enter');
    confirmBrowserIdentity($page)
        ->assertScript('() => typeof window.releaseMismatchedKey === "function"')
        ->keys($trigger, 'Tab')
        ->assertSeeIn('button:focus', 'Cancel');

    $page->script('() => window.releaseMismatchedKey()');
    $page->assertSee('Could not load two-factor setup. Choose Enable 2FA to try again.')
        ->assertVisible($trigger.':focus[aria-busy="false"]')
        ->assertMissing('[role="dialog"]')
        ->assertScript('() => window.setupKeyRequests === 1');

    $page->script(<<<'JS'
        () => {
            const trigger = document.querySelector('#two-factor-setup-trigger');
            trigger.click();
            trigger.click();
        }
        JS);

    confirmBrowserIdentity($page)->assertScript('() => typeof window.releaseSetupKey === "function"')
        ->assertVisible($trigger.'[aria-busy="true"] svg')
        ->assertMissing('[role="dialog"]')
        ->keys(Selector::getByRoleSelector('button', ['name' => 'Cancel', 'exact' => true]), 'Enter')
        ->assertVisible($trigger.':focus[aria-busy="false"]')
        ->assertScript('() => window.enableRequests === 2 && window.heldSetupSignal.aborted')
        ->keys($trigger, 'Enter');
    confirmBrowserIdentity($page)
        ->assertVisible($setupKey)
        ->keys(':focus', 'Escape')
        ->assertMissing('[role="dialog"]');

    $page->script('() => window.releaseSetupKey()');
    $page->assertMissing('[role="dialog"]')
        ->assertVisible($trigger.':focus')
        ->assertScript('() => window.setupKeyRequests === 3 && window.setupReads.length === 6 && window.setupReads.every(Boolean)');
});

it('restarts two-factor setup with fresh confirmation after setup expires', function (): void {
    config(['auth.password_timeout' => 600]);
    signInForBrowserConfirmation(User::factory()->create(), hasConfirmedPassword: true);
    $securityPath = route('security.edit', absolute: false);
    $trigger = '#two-factor-setup-trigger';
    $page = visit($securityPath)->assertVisible($trigger);

    $page->script(<<<'JS'
        () => {
            const fetchFromServer = window.fetch.bind(window);
            window.fetch = (input, options) => {
                if (new URL(input.url ?? input, location.href).pathname !== '/user/two-factor-secret-key') {
                    return fetchFromServer(input, options);
                }

                window.fetch = fetchFromServer;
                return new Promise((resolve, reject) => {
                    window.releaseSetupKey = async () => {
                        try {
                            const response = await fetchFromServer(input, options);
                            resolve(response);
                            return response.status;
                        } catch (error) {
                            reject(error);
                            throw error;
                        }
                    };
                });
            };
        }
        JS);

    $page->keys($trigger, 'Enter');
    confirmBrowserIdentity($page)
        ->assertScript('() => typeof window.releaseSetupKey === "function"')
        ->assertMissing('[role="dialog"]');

    $this->travel(301)->seconds();
    expect($page->script('() => window.releaseSetupKey()'))->toBe(423);

    $page->assertPathIs($securityPath)
        ->assertSee('Could not load two-factor setup. Choose Enable 2FA to try again.')
        ->keys($trigger, 'Enter');
    confirmBrowserIdentity($page)
        ->assertVisible(Selector::getByRoleSelector('textbox', ['name' => 'Authenticator setup key', 'exact' => true]));
});
