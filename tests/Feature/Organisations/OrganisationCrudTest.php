<?php

declare(strict_types=1);

use App\Enums\OrganisationRoleEnum;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('a verified user creates an organisation and becomes its owner', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->post(route('organisations.store'), [
            'name' => 'Acme Corp',
            'slug' => 'acme-corp',
        ]);

    $organisation = Organisation::query()->where('slug', 'acme-corp')->firstOrFail();

    $response->assertRedirect(route('organisations.show', $organisation));

    expect($organisation->name)->toBe('Acme Corp');

    $membership = OrganisationMembership::query()
        ->where('organisation_id', $organisation->getKey())
        ->where('user_id', $user->getKey())
        ->firstOrFail();

    expect($membership->roles)->toBe([OrganisationRoleEnum::Owner->value]);
});

test('slug is derived from the name when omitted', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('organisations.store'), [
            'name' => 'Qiick Labs',
        ])
        ->assertRedirect();

    expect(Organisation::query()->where('slug', 'qiick-labs')->exists())->toBeTrue();
});

test('an explicitly blank slug is rejected instead of derived', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('organisations.store'), [
            'name' => 'Acme Corp',
            'slug' => '',
        ])
        ->assertSessionHasErrors('slug');

    expect(Organisation::query()->where('name', 'Acme Corp')->exists())->toBeFalse();
});

test('members see their organisations; outsiders are forbidden', function () {
    $owner = User::factory()->create();
    $outsider = User::factory()->create();
    $organisation = createOrganisationWithOwner($owner, [
        'name' => 'Private Org',
        'slug' => 'private-org',
    ]);

    $this->actingAs($owner)
        ->get(route('organisations.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('organisations/index')
            ->has('organisations.data', 1)
            ->where('editableOrganisationIds', [$organisation->id])
            ->where('organisations.data.0.slug', 'private-org'));

    $this->actingAs($outsider)
        ->get(route('organisations.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('organisations/index')
            ->has('organisations.data', 0)
            ->where('editableOrganisationIds', []));

    $this->actingAs($outsider)
        ->get(route('organisations.show', $organisation))
        ->assertForbidden();
});

test('an instance admin lists every organisation', function () {
    $owner = User::factory()->create();
    $admin = User::factory()->instanceAdmin()->create();
    createOrganisationWithOwner($owner, ['name' => 'Hidden', 'slug' => 'hidden']);

    $this->actingAs($admin)
        ->get(route('organisations.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('organisations.data', 1)
            ->where('organisations.data.0.slug', 'hidden'));
});

test('an owner updates and deletes the organisation', function () {
    $owner = User::factory()->create();
    $organisation = createOrganisationWithOwner($owner, [
        'name' => 'Old Name',
        'slug' => 'old-name',
    ]);

    $this->actingAs($owner)
        ->put(route('organisations.update', $organisation), [
            'name' => 'New Name',
            'slug' => 'new-name',
            'is_mfa_required' => '0',
        ])
        ->assertRedirect(route('organisations.settings', $organisation));

    expect($organisation->fresh()->name)->toBe('New Name');
    expect($organisation->fresh()->slug)->toBe('new-name');

    $this->actingAs($owner)
        ->delete(route('organisations.destroy', $organisation))
        ->assertRedirect(route('organisations.index'));

    expect(Organisation::query()->where('slug', 'new-name')->exists())->toBeFalse();
});

test('a member without manage rights cannot update the organisation', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $organisation = createOrganisationWithOwner($owner, ['slug' => 'locked']);

    organisationMembershipFixture([
        'organisation_id' => $organisation->getKey(),
        'user_id' => $member->getKey(),
        'roles' => [OrganisationRoleEnum::Member->value],
    ]);

    $this->actingAs($member)
        ->get(route('organisations.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('organisations.data.0.id', $organisation->id)
            ->where('editableOrganisationIds', []));

    $this->actingAs($member)
        ->put(route('organisations.update', $organisation), [
            'name' => 'Hacked',
            'slug' => 'locked',
            'is_mfa_required' => '1',
        ])
        ->assertForbidden();
});

test('creating organisations is throttled per user', function () {
    config(['oidc.rate_limits.organisation_creations_per_hour' => 2]);
    $user = User::factory()->create();
    $this->actingAs($user);

    foreach (['First', 'Second'] as $name) {
        $this->post(route('organisations.store'), ['name' => $name])->assertRedirect();
    }

    $this->post(route('organisations.store'), ['name' => 'Third'])->assertTooManyRequests();

    $this->actingAs(User::factory()->create())
        ->post(route('organisations.store'), ['name' => 'Someone else'])
        ->assertRedirect();

    expect(Organisation::query()->count())->toBe(3);
});

test('a member sees the organisation with its members, and an outsider is refused', function () {
    $owner = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $organisation = createOrganisationWithOwner($owner, ['name' => 'Acme Corp', 'slug' => 'acme-corp']);

    $this->actingAs($owner)
        ->get(route('organisations.show', $organisation))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('organisations/show')
            ->where('organisation.name', 'Acme Corp')
            ->where('members.data.0.name', 'Ada Lovelace')
            ->where('members.data.0.roles', [OrganisationRoleEnum::Owner->value])
            ->where('can.manageMembers', true));

    $this->actingAs(User::factory()->create())
        ->get(route('organisations.show', $organisation))
        ->assertForbidden();
});
