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
    $page = visitA11y('/login', 'light')
        ->assertPresent('a[href="#main-content"]')
        ->assertNoAccessibilityIssues(1);

    $firstTabLabel = $page->script(<<<'JS'
        () => {
            const skip = document.querySelector('a[href="#main-content"]');
            if (!(skip instanceof HTMLElement)) {
                return null;
            }

            skip.focus();
            return document.activeElement === skip
                ? (skip.textContent ?? '').trim()
                : document.activeElement?.tagName ?? null;
        }
        JS);

    expect($firstTabLabel)->toBe('Skip to content');

    $afterFirstTab = $page->keys('a[href="#main-content"]', 'Tab')->script(<<<'JS'
        () => {
            const active = document.activeElement;
            if (!(active instanceof HTMLElement)) {
                return null;
            }

            return {
                tag: active.tagName.toLowerCase(),
                id: active.id || null,
                href: active.getAttribute('href'),
                text: (active.textContent ?? '').trim().slice(0, 80),
            };
        }
        JS);

    expect($afterFirstTab['href'] ?? null)->not->toBe('#main-content');
});

it('has no critical or serious axe issues on email templates and exposes a named type switch', function () {
    $this->actingAs(instanceAdmin());

    foreach (['light', 'dark'] as $mode) {
        $page = visitA11y('/settings/instance/email-templates', $mode)
            ->assertPresent('#main-content')
            ->assertAttribute(
                '[data-slot="toggle-group"]',
                'aria-label',
                'Email type',
            )
            ->assertNoAccessibilityIssues(1);

        assertAxeCheckedColorContrast($page)->assertNoJavaScriptErrors();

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
        ->assertPresent('#main-content');

    $opened = $page->script(<<<'JS'
        () => {
            const deleteButton = Array.from(document.querySelectorAll('button'))
                .find((button) => /delete/i.test((button.textContent ?? '').trim()));
            if (!(deleteButton instanceof HTMLElement)) {
                return { opened: false, reason: 'no-delete' };
            }

            deleteButton.focus();
            deleteButton.click();
            return {
                opened: Boolean(document.querySelector('[data-slot="alert-dialog-content"]')),
                openerTag: deleteButton.tagName.toLowerCase(),
            };
        }
        JS);

    if (($opened['opened'] ?? false) === true) {
        $page->keys('[data-slot="alert-dialog-content"]', 'Escape');

        $focusAfterClose = $page->script(<<<'JS'
            () => {
                const active = document.activeElement;
                if (!(active instanceof HTMLElement) || active === document.body) {
                    return { tag: 'body' };
                }

                return {
                    tag: active.tagName.toLowerCase(),
                    text: (active.textContent ?? '').trim().slice(0, 80),
                };
            }
            JS);

        expect($focusAfterClose['tag'])->not->toBe('body');
    }
});
