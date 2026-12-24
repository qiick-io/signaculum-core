<?php

declare(strict_types=1);

use App\Enums\OrganisationRoleEnum;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\User;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

it('pages and searches the organisations, and names the editable ones of the page only', function (): void {
    Organisation::factory()->count(25)->create();
    $wanted = Organisation::factory()->create(['name' => 'Zebra Works', 'slug' => 'zebra-works']);
    $this->actingAs(instanceAdmin());

    $this->get(route('organisations.index'))->assertInertia(fn (AssertableInertia $page) => $page
        ->has('organisations.data', 20)
        ->where('organisations.total', 26)
        ->has('editableOrganisationIds', 20));

    foreach (['zebra', 'BRA-WOR'] as $search) {
        $this->get(route('organisations.index', ['search' => $search]))->assertInertia(fn (AssertableInertia $page) => $page
            ->has('organisations.data', 1)
            ->where('organisations.data.0.id', $wanted->id)
            ->where('editableOrganisationIds', [$wanted->id])
            ->where('search', $search));
    }
});

it('searches the members and the invitations of one organisation', function (): void {
    $owner = User::factory()->create(['first_name' => 'Olivia', 'last_name' => 'Owner']);
    $member = User::factory()->create(['first_name' => 'Mia', 'last_name' => 'Member']);
    $organisation = sharedOrganisationFixture($owner, $member);

    foreach (range(1, 21) as $number) {
        OrganisationInvitation::query()->forceCreate([
            'public_id' => (string) Str::uuid(),
            'organisation_id' => $organisation->id,
            'email' => "invitee{$number}@example.test",
            'roles' => [OrganisationRoleEnum::Member->value],
            'token_hash' => hash('sha256', "token-{$number}"),
            'invited_by_user_id' => $owner->id,
            'expires_at' => now()->addDay(),
        ]);
    }

    $this->actingAs($owner);
    $this->get(route('organisations.show', [$organisation, 'search' => 'mia member']))->assertInertia(fn (AssertableInertia $page) => $page
        ->has('members.data', 1)
        ->where('members.data.0.user_id', $member->id));
    $this->get(route('organisations.invitations.index', $organisation))->assertInertia(fn (AssertableInertia $page) => $page
        ->has('invitations.data', 20)
        ->where('invitations.total', 21));
    $this->get(route('organisations.invitations.index', [$organisation, 'search' => 'invitee21@']))->assertInertia(fn (AssertableInertia $page) => $page
        ->has('invitations.data', 1)
        ->where('invitations.data.0.email', 'invitee21@example.test'));
});

it('offers only active people of the actor\'s perimeter who are not members yet', function (): void {
    $owner = User::factory()->create();
    $member = User::factory()->create(['first_name' => 'Shared', 'last_name' => 'Member']);
    $candidate = User::factory()->create(['first_name' => 'Shared', 'last_name' => 'Candidate']);
    $inactive = User::factory()->create(['first_name' => 'Shared', 'last_name' => 'Inactive', 'is_active' => false]);
    $stranger = User::factory()->create(['first_name' => 'Shared', 'last_name' => 'Stranger']);
    $organisation = sharedOrganisationFixture($owner, $member);
    sharedOrganisationFixture($owner, $member, $candidate, $inactive);
    $options = fn (User $actor) => $this->actingAs($actor)->getJson(route('organisations.member-options', [$organisation, 'search' => 'shared']));

    expect($options($owner)->assertOk()->json('data.*.id'))->toBe([$candidate->id])
        ->and($options(instanceAdmin())->assertOk()->json('data.*.id'))->toBe([$candidate->id, $stranger->id]);

    $options($member)->assertForbidden();
    $options($stranger)->assertForbidden();
});
