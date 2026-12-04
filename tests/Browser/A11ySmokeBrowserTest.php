<?php

declare(strict_types=1);

use App\Models\User;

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
        $page = visitA11y('/settings/instance/email-templates', $mode)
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
    $this->actingAs($admin);
    $organisation = createOrganizationWithOwner($admin, [
        'name' => 'A11y Org',
        'slug' => 'a11y-org',
    ]);

    foreach (['light', 'dark'] as $mode) {
        $page = visitA11y('/organizations/'.$organisation->slug.'/settings', $mode)
            ->assertPresent('#main-content')
            ->assertNoAccessibilityIssues(1);

        assertAxeCheckedColorContrast($page)->assertNoJavaScriptErrors();
    }

    $page = visitA11y('/organizations/'.$organisation->slug.'/settings', 'light')
        ->assertPresent('#main-content')
        ->assertPresent('[data-test="organisation-delete"]');

    $page->click('[data-test="organisation-delete"]')
        ->assertPresent('[data-slot="alert-dialog-content"]');

    $page->keys('[data-slot="alert-dialog-content"]', 'Escape')
        ->assertMissing('[data-slot="alert-dialog-content"]');

    $focusAfterClose = $page->script(<<<'JS'
        () => {
            const active = document.activeElement;
            if (!(active instanceof HTMLElement) || active === document.body) {
                return { tag: 'body', dataTest: null, text: null };
            }

            return {
                tag: active.tagName.toLowerCase(),
                dataTest: active.getAttribute('data-test'),
                text: (active.textContent ?? '').trim().slice(0, 80),
            };
        }
        JS);

    expect($focusAfterClose['dataTest'] ?? null)->toBe('organisation-delete')
        ->and($focusAfterClose['tag'] ?? null)->toBe('button');
});

it('keeps focus on the two-factor setup button when setup data arrives after dismissal', function () {
    $this->actingAs(User::factory()->create())
        ->withSession(['auth.password_confirmed_at' => time()]);

    $page = visit('/settings/security')
        ->assertSee('Enable 2FA');

    // Hold the real QR request until the dialog has closed and focus has returned.
    $page->script(<<<'JS'
        () => {
            window.XMLHttpRequest = class extends XMLHttpRequest {
                open(method, url, ...parameters) {
                    this.isSetupQrRequest = new URL(url, location.href).pathname === '/user/two-factor-qr-code';
                    super.open(method, url, ...parameters);
                }

                send(body) {
                    if (this.isSetupQrRequest) {
                        window.releaseTwoFactorQrRequest = () => super.send(body);
                        return;
                    }

                    super.send(body);
                }
            };
        }
        JS);

    $page->press('Enable 2FA')
        ->assertPresent('[role="dialog"]')
        ->assertScript('() => typeof window.releaseTwoFactorQrRequest === "function"')
        ->keys('[role="dialog"]', 'Escape')
        ->assertMissing('[role="dialog"]');

    $page->assertSeeIn('button:focus', 'Enable 2FA');
    $page->script('() => window.releaseTwoFactorQrRequest()');
    $page->assertSee('Continue setup')
        ->assertSeeIn('button:focus', 'Continue setup');
});
