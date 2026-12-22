<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Auth;

/*
 * Shared by the browser accessibility smoke: theme visit helpers and axe contrast proof.
 */

/**
 * Visits a page with the Playwright colour scheme of the mode, then forces the theme classes so
 * the tokens of the mode apply whatever the stored appearance is.
 *
 * @param  'light'|'dark'|'high-contrast'  $mode
 */
function visitA11y(string $path, string $mode): mixed
{
    $page = $mode === 'dark' ? visit($path)->inDarkMode() : visit($path)->inLightMode();

    return applyA11yMode($page, $mode);
}

function confirmBrowserIdentity(mixed $page): mixed
{
    $prompt = $page->page()->locator('[role="alertdialog"]:has(input[autocomplete="current-password"])');
    $prompt->locator('input[autocomplete="current-password"]')->fill('password');
    $prompt->locator('button[type="submit"]')->click();

    return $page;
}

function signInForBrowserConfirmation(User $account, bool $hasConfirmedPassword = false): void
{
    $session = [Auth::guard('web')->getName() => $account->id];
    if ($hasConfirmedPassword) {
        $session['auth.password_confirmed_at'] = now()->getTimestamp();
    }

    test()->actingAs($account)->withSession($session);
}

/**
 * Force theme class + `color-scheme` together after first paint.
 *
 * @param  'light'|'dark'|'high-contrast'  $mode
 */
function applyA11yMode(mixed $page, string $mode): mixed
{
    if ($mode === 'light') {
        return $page->assertScript(
            '() => { const root = document.documentElement; root.classList.remove("dark", "high-contrast"); root.style.colorScheme = "light"; return !root.classList.contains("dark") && root.style.colorScheme === "light"; }',
            true,
        );
    }

    if ($mode === 'dark') {
        return $page->assertScript(
            '() => { const root = document.documentElement; root.classList.add("dark"); root.classList.remove("high-contrast"); root.style.colorScheme = "dark"; return root.classList.contains("dark") && root.style.colorScheme === "dark"; }',
            true,
        );
    }

    return $page->assertScript(
        '() => { const root = document.documentElement; root.classList.add("high-contrast"); root.classList.remove("dark"); root.style.colorScheme = "light"; return root.classList.contains("high-contrast") && !root.classList.contains("dark") && root.style.colorScheme === "light"; }',
        true,
    );
}

/**
 * Asserts that axe really evaluated `color-contrast` on the page (app-ui docs/theme-tokens.md).
 * Call it after `assertNoAccessibilityIssues()`, which loads axe on the page.
 */
function assertAxeCheckedColorContrast(mixed $page): mixed
{
    expect($page->script(<<<'JS'
        async () => (await window.axe.run({ runOnly: ['color-contrast'] }))
            .incomplete.filter((result) => result.error)
            .map((result) => result.error.message ?? String(result.error))
        JS))->toBe([]);

    $wcag22AxeScript = getenv('QIICK_WCAG22_AXE_SCRIPT');

    if ($wcag22AxeScript !== false) {
        expect(is_file($wcag22AxeScript))->toBeTrue();
        assertSharedWcag22Result(
            $page->script((string) file_get_contents($wcag22AxeScript)),
            $page->script('() => location.pathname'),
        );
    }

    return $page;
}

/**
 * Records machine findings before asserting so CI can surface manual review even if a check fails.
 *
 * @param  array{rule: string, violations: array, needsReview: array}  $result
 */
function assertSharedWcag22Result(array $result, string $pageLabel): void
{
    $reportPath = getenv('QIICK_WCAG22_REPORT');

    if ($reportPath !== false) {
        $line = json_encode([...$result, 'page' => $pageLabel], JSON_THROW_ON_ERROR).PHP_EOL;
        expect(file_put_contents($reportPath, $line, FILE_APPEND | LOCK_EX))->not->toBeFalse();
    }

    expect($result['violations'])->toBe([]);
}
