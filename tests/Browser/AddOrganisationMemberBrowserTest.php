<?php

declare(strict_types=1);

use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\User;

require_once __DIR__.'/BrowserSeedHelpers.php';

it('adds a member found by name', function (): void {
    syncPermissions();
    $candidate = User::factory()->create(['first_name' => 'Mia', 'last_name' => 'Member']);
    $organisation = Organisation::factory()->create(['name' => 'Acme']);
    signInForBrowserConfirmation(instanceAdmin(), hasConfirmedPassword: true);

    $page = visit("/organisations/{$organisation->id}")
        ->assertDisabled('button:has-text("Add member")')
        ->click('[role="combobox"][aria-label="Person"]')
        ->fill('[data-slot="popover-content"] input', 'mia member')
        ->click('[role="option"]:has-text("Mia Member")')
        ->assertNoAccessibilityIssues(1);
    $page->page()->locator('body')->press('Escape');
    $page->click('button:has-text("Add member")')->assertSee('Confirm it’s you');
    expect(OrganisationMembership::query()->where('user_id', $candidate->id)->exists())->toBeFalse();

    confirmBrowserIdentity($page)->assertSee('Member added.')
        ->assertPresent('tbody td:has-text("Mia Member")')
        ->assertPresent('[data-test="sidebar-menu-button"] [data-slot="avatar-fallback"][aria-hidden="true"]')
        ->assertPresent('button[aria-label="Save: Mia Member"]')
        ->assertPresent('button[aria-label="Remove: Mia Member"]')
        ->assertPresent('[role="checkbox"][aria-label="Owner: Mia Member"]')
        ->assertNoJavaScriptErrors();

    // A fresh page: axe measures the contrast of the toast while it is still fading in.
    visit("/organisations/{$organisation->id}")
        ->assertPresent('button[aria-label="Remove: Mia Member"]')
        ->assertMissing('[data-sonner-toast]')
        ->assertNoAccessibilityIssues(1);

    expect(OrganisationMembership::query()->where('user_id', $candidate->id)->where('organisation_id', $organisation->id)->exists())->toBeTrue();
});
