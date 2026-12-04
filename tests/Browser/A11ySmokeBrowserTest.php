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

    $tabOrder = $page->script(<<<'JS'
        () => {
            const isVisibleForTab = (element) => {
                if (!(element instanceof HTMLElement)) {
                    return false;
                }

                if (element.hasAttribute('disabled') || element.getAttribute('aria-hidden') === 'true') {
                    return false;
                }

                const tabIndex = element.tabIndex;
                if (tabIndex < 0) {
                    return false;
                }

                const style = window.getComputedStyle(element);
                if (style.visibility === 'hidden' || style.display === 'none') {
                    return false;
                }

                return true;
            };

            const focusableSelector = [
                'a[href]',
                'button:not([disabled])',
                'input:not([disabled]):not([type="hidden"])',
                'select:not([disabled])',
                'textarea:not([disabled])',
                '[tabindex]:not([tabindex="-1"])',
            ].join(',');

            return Array.from(document.querySelectorAll(focusableSelector))
                .filter(isVisibleForTab)
                .slice(0, 5)
                .map((element) => ({
                    tag: element.tagName.toLowerCase(),
                    id: element.id || null,
                    href: element.getAttribute('href'),
                    text: (element.textContent ?? '').trim().slice(0, 80),
                    tabIndex: element.tabIndex,
                }));
        }
        JS);

    expect($tabOrder[0]['href'] ?? null)->toBe('#main-content')
        ->and($tabOrder[0]['text'] ?? null)->toBe('Skip to content');

    $page->script(<<<'JS'
        () => {
            let sentinel = document.getElementById('a11y-tab-sentinel');

            if (!(sentinel instanceof HTMLElement)) {
                sentinel = document.createElement('button');
                sentinel.id = 'a11y-tab-sentinel';
                sentinel.type = 'button';
                sentinel.textContent = 'Sentinel';
                document.body.prepend(sentinel);
            }

            sentinel.focus();

            return document.activeElement === sentinel;
        }
        JS);

    $firstTabStop = $page->keys('#a11y-tab-sentinel', 'Tab')->script(<<<'JS'
        () => {
            const active = document.activeElement;
            if (!(active instanceof HTMLElement)) {
                return null;
            }

            return {
                href: active.getAttribute('href'),
                text: (active.textContent ?? '').trim().slice(0, 80),
                id: active.id || null,
            };
        }
        JS);

    expect($firstTabStop['href'] ?? null)->toBe('#main-content')
        ->and($firstTabStop['text'] ?? null)->toBe('Skip to content');

    expect($page->script(<<<'JS'
        () => document.querySelector('#email')?.hasAttribute('autofocus') ?? false
        JS))->toBeFalse();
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

        $page->click('label[for="email-template-type-reset"]');

        $selection = $page->script(<<<'JS'
            () => {
                const checked = document.querySelector(
                    '[data-test="email-template-type"] [role="radio"][aria-checked="true"]',
                );
                const panel = document.querySelector('[data-test="email-template-panel"]');
                const subject = document.querySelector('#email-template-subject');

                if (!(checked instanceof HTMLElement) || !(panel instanceof HTMLElement)) {
                    return null;
                }

                return {
                    selectedId: checked.id,
                    panelType: panel.getAttribute('data-template-type'),
                    panelLabelledBy: panel.getAttribute('aria-labelledby'),
                    panelSubject: subject instanceof HTMLInputElement ? subject.value : null,
                };
            }
            JS);

        expect($selection['selectedId'] ?? null)->toBe('email-template-type-reset')
            ->and($selection['panelType'] ?? null)->toBe('reset')
            ->and($selection['panelLabelledBy'] ?? null)->toBe('email-template-type-reset')
            ->and($selection['panelSubject'] ?? null)->not->toBeNull();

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
