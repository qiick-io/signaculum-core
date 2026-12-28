<?php

declare(strict_types=1);

use App\Enums\OrganisationRoleEnum;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\User;

function organisationOwnedBy(User $owner, array $attributes = []): Organisation
{
    $organisation = Organisation::factory()->create($attributes);

    organisationMembershipFixture([
        'organisation_id' => $organisation->getKey(),
        'user_id' => $owner->getKey(),
        'roles' => [OrganisationRoleEnum::Owner->value],
    ]);

    return $organisation;
}

test('an owner adds a member with several roles', function () {
    $this->withIdentityConfirmationFixture();
    $owner = User::factory()->create();
    $newMember = User::factory()->create();
    sharedOrganisationFixture($owner, $newMember);
    $organisation = organisationOwnedBy($owner, ['slug' => 'multi-role']);

    $this->actingAs($owner)
        ->post(route('organisations.members.store', $organisation), [
            'user_id' => $newMember->getKey(),
            'roles' => [
                OrganisationRoleEnum::Admin->value,
                OrganisationRoleEnum::Billing->value,
            ],
        ])
        ->assertRedirect(route('organisations.show', $organisation));

    $membership = OrganisationMembership::query()
        ->where('organisation_id', $organisation->getKey())
        ->where('user_id', $newMember->getKey())
        ->firstOrFail();

    expect($membership->roles)->toBe([
        OrganisationRoleEnum::Admin->value,
        OrganisationRoleEnum::Billing->value,
    ]);
});

test('an owner updates member roles', function () {
    $this->withIdentityConfirmationFixture();
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $organisation = organisationOwnedBy($owner, ['slug' => 'roles-update']);

    organisationMembershipFixture([
        'organisation_id' => $organisation->getKey(),
        'user_id' => $member->getKey(),
        'roles' => [OrganisationRoleEnum::Member->value],
    ]);

    $this->actingAs($owner)
        ->put(route('organisations.members.update', [$organisation, $member]), [
            'roles' => [
                OrganisationRoleEnum::Admin->value,
                OrganisationRoleEnum::Member->value,
            ],
        ])
        ->assertRedirect(route('organisations.show', $organisation));

    $membership = OrganisationMembership::query()
        ->where('organisation_id', $organisation->getKey())
        ->where('user_id', $member->getKey())
        ->firstOrFail();

    expect($membership->roles)->toBe([
        OrganisationRoleEnum::Admin->value,
        OrganisationRoleEnum::Member->value,
    ]);
});

test('the owner role is outside delegated membership management', function () {
    $owner = User::factory()->create();
    $administrator = User::factory()->create();
    $organisation = organisationOwnedBy($owner);
    organisationMembershipFixture([
        'organisation_id' => $organisation->id,
        'user_id' => $administrator->id,
        'roles' => [OrganisationRoleEnum::Admin->value],
    ]);

    $this->actingAs($administrator)
        ->putJson(route('organisations.members.update', [$organisation, $administrator]), [
            'roles' => [OrganisationRoleEnum::Owner->value],
        ])->assertForbidden();
    $this->deleteJson(route('organisations.members.destroy', [$organisation, $owner]))->assertForbidden();
    $this->deleteJson(route('organisations.destroy', $organisation))->assertForbidden();
    $this->postJson(route('organisations.invitations.store', $organisation), [
        'email' => 'invitee@example.test',
        'roles' => [OrganisationRoleEnum::Owner->value],
    ])->assertForbidden();
});

test('a confirmed platform administrator can appoint an owner of an ownerless organisation', function () {
    $administrator = instanceAdmin();
    $organisation = Organisation::factory()->create();
    $successor = User::factory()->create();
    $payload = ['user_id' => $successor->id, 'roles' => [OrganisationRoleEnum::Owner->value]];

    $this->actingAs($administrator)->postJson(route('organisations.members.store', $organisation), $payload)->assertStatus(423);

    if (method_exists($this, 'withIdentityConfirmationFixture')) {
        $this->withIdentityConfirmationFixture();
    }

    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()])
        ->postJson(route('organisations.members.store', $organisation), $payload)->assertRedirect();

    expect($organisation->memberships()->where('user_id', $successor->id)->firstOrFail()->roles)
        ->toBe([OrganisationRoleEnum::Owner->value]);
});

test('the last owner cannot be removed or demoted', function () {
    $this->withIdentityConfirmationFixture();
    $owner = User::factory()->create();
    $organisation = organisationOwnedBy($owner, ['slug' => 'last-owner']);

    $this->actingAs($owner)
        ->delete(route('organisations.members.destroy', [$organisation, $owner]))
        ->assertRedirect()
        ->assertSessionHasErrors('member');

    expect(OrganisationMembership::query()
        ->where('organisation_id', $organisation->getKey())
        ->where('user_id', $owner->getKey())
        ->exists())->toBeTrue();

    $this->actingAs($owner)
        ->from(route('organisations.show', $organisation))
        ->put(route('organisations.members.update', [$organisation, $owner]), [
            'roles' => [OrganisationRoleEnum::Admin->value],
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('roles');

    $membership = OrganisationMembership::query()
        ->where('organisation_id', $organisation->getKey())
        ->where('user_id', $owner->getKey())
        ->firstOrFail();

    expect($membership->roles)->toBe([OrganisationRoleEnum::Owner->value]);
});

test('a second owner can be removed after another owner remains', function () {
    $this->withIdentityConfirmationFixture();
    $owner = User::factory()->create();
    $coOwner = User::factory()->create();
    $organisation = organisationOwnedBy($owner, ['slug' => 'two-owners']);

    organisationMembershipFixture([
        'organisation_id' => $organisation->getKey(),
        'user_id' => $coOwner->getKey(),
        'roles' => [OrganisationRoleEnum::Owner->value],
    ]);

    $this->actingAs($owner)
        ->delete(route('organisations.members.destroy', [$organisation, $coOwner]))
        ->assertRedirect(route('organisations.show', $organisation));

    expect(OrganisationMembership::query()
        ->where('organisation_id', $organisation->getKey())
        ->where('user_id', $coOwner->getKey())
        ->exists())->toBeFalse();

    expect($organisation->ownerCount())->toBe(1);
});

test('a plain member cannot manage other members', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $other = User::factory()->create();
    $organisation = organisationOwnedBy($owner, ['slug' => 'no-manage']);

    organisationMembershipFixture([
        'organisation_id' => $organisation->getKey(),
        'user_id' => $member->getKey(),
        'roles' => [OrganisationRoleEnum::Member->value],
    ]);

    $this->actingAs($member)
        ->post(route('organisations.members.store', $organisation), [
            'user_id' => $other->getKey(),
            'roles' => [OrganisationRoleEnum::Member->value],
        ])
        ->assertForbidden();
});

test('an owner cannot add someone known only through a read-only organisation membership', function () {
    $this->withIdentityConfirmationFixture();
    $actor = User::factory()->create();
    $managedOrganisation = organisationOwnedBy($actor);
    $otherMember = User::factory()->create();
    $readableOrganisation = organisationOwnedBy($otherMember);
    organisationMembershipFixture([
        'organisation_id' => $readableOrganisation->id,
        'user_id' => $actor->id,
        'roles' => [OrganisationRoleEnum::Member->value],
    ]);

    $this->actingAs($actor)->get(route('organisations.show', $readableOrganisation))->assertOk();
    $this->post(route('organisations.members.store', $managedOrganisation), [
        'user_id' => $otherMember->id,
        'roles' => [OrganisationRoleEnum::Member->value],
    ])->assertNotFound();

    $this->assertDatabaseMissing('organisation_user', ['organisation_id' => $managedOrganisation->id, 'user_id' => $otherMember->id]);
});

test('adding an existing member fails validation', function () {
    $this->withIdentityConfirmationFixture();
    $owner = User::factory()->create();
    $organisation = organisationOwnedBy($owner, ['slug' => 'duplicate']);

    $this->actingAs($owner)
        ->from(route('organisations.show', $organisation))
        ->post(route('organisations.members.store', $organisation), [
            'user_id' => $owner->getKey(),
            'roles' => [OrganisationRoleEnum::Member->value],
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('user_id');
});
