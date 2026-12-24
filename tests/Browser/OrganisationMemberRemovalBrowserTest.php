<?php

declare(strict_types=1);

use App\Enums\OrganisationRoleEnum;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\User;

require_once __DIR__.'/BrowserSeedHelpers.php';

it('removes a member only after a confirmation and shows why the last owner stays', function (): void {
    syncPermissions();
    $owner = User::factory()->create(['first_name' => 'Olivia', 'last_name' => 'Owner']);
    $member = User::factory()->create(['first_name' => 'Mia', 'last_name' => 'Member']);
    $organisation = Organisation::factory()->create(['name' => 'Acme']);
    organisationMembershipFixture(['organisation_id' => $organisation->id, 'user_id' => $owner->id, 'roles' => [OrganisationRoleEnum::Owner->value]]);
    organisationMembershipFixture(['organisation_id' => $organisation->id, 'user_id' => $member->id, 'roles' => [OrganisationRoleEnum::Member->value]]);
    $isMember = fn (User $user): bool => OrganisationMembership::query()->where('user_id', $user->id)->exists();

    signInForBrowserConfirmation($owner);
    $removeButton = fn (string $name): string => "tr:has-text(\"{$name}\") button:has-text(\"Remove\")";

    $page = visit("/organisations/{$organisation->id}")
        ->click($removeButton('Mia Member'))
        ->assertSee('Remove Mia Member?')
        ->wait(0.5) // The dialog fades in, and axe measures the contrast.
        ->assertNoAccessibilityIssues(1);
    expect($isMember($member))->toBeTrue();

    $page->click('[role="alertdialog"] button:has-text("Cancel")')->assertDontSee('Remove Mia Member?');
    expect($isMember($member))->toBeTrue();

    $page->click($removeButton('Mia Member'))
        ->click('[role="alertdialog"] button:has-text("Remove")')
        ->assertSee('Member removed.')
        ->assertDontSee('Mia Member');
    expect($isMember($member))->toBeFalse();

    $page->click($removeButton('Olivia Owner'))
        ->click('[role="alertdialog"] button:has-text("Remove")')
        ->assertSee('Confirm it’s you');
    confirmBrowserIdentity($page)
        ->assertSee('An organisation must keep at least one owner.');
    expect($isMember($owner))->toBeTrue();
});
