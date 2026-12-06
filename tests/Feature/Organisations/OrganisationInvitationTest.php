<?php

declare(strict_types=1);

use App\Enums\OrganisationRoleEnum;
use App\Jobs\DeliverOrganisationInvitationJob;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\OrganisationMembership;
use App\Models\User;
use App\Notifications\OrganisationInvitationNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

function invitationOrganisationOwnedBy(User $owner, array $attributes = []): Organisation
{
    $organisation = Organisation::factory()->create($attributes);

    organisationMembershipFixture([
        'organisation_id' => $organisation->getKey(),
        'user_id' => $owner->getKey(),
        'roles' => [OrganisationRoleEnum::Owner->value],
    ]);

    return $organisation;
}

test('invitation jobs contain only the row id and clear the delivery token after sending', function () {
    Queue::fake();
    Notification::fake();
    $owner = User::factory()->create();
    $organisation = invitationOrganisationOwnedBy($owner);

    $this->actingAs($owner)->post(route('organisations.invitations.store', $organisation), [
        'email' => 'invitee@example.test',
        'roles' => [OrganisationRoleEnum::Member->value],
    ])->assertRedirect();

    $invitation = OrganisationInvitation::query()->sole();
    $job = Queue::pushed(DeliverOrganisationInvitationJob::class)->sole();
    expect($job->invitationId)->toBe($invitation->id)
        ->and(serialize($job))->not->toContain($invitation->delivery_secret)
        ->and($invitation->getRawOriginal('delivery_secret'))->not->toBe($invitation->delivery_secret)
        ->and($invitation->token_hash)->toBe(hash('sha256', $invitation->delivery_secret));

    $job->handle();

    Notification::assertSentOnDemand(OrganisationInvitationNotification::class);
    expect($invitation->refresh()->delivery_secret)->toBeNull();
});

test('an owner invites a member by email and stores a hashed token', function () {
    Notification::fake();

    $owner = User::factory()->create();
    $organisation = invitationOrganisationOwnedBy($owner, ['slug' => 'invite-acme']);

    $this->actingAs($owner)
        ->post(route('organisations.invitations.store', $organisation), [
            'email' => 'New.Member@Example.test',
            'roles' => [OrganisationRoleEnum::Member->value, OrganisationRoleEnum::Billing->value],
        ])
        ->assertRedirect(route('organisations.invitations.index', $organisation));

    $invitation = OrganisationInvitation::query()
        ->where('organisation_id', $organisation->getKey())
        ->where('email', 'new.member@example.test')
        ->firstOrFail();

    expect($invitation->roles)->toBe([
        OrganisationRoleEnum::Member->value,
        OrganisationRoleEnum::Billing->value,
    ])
        ->and($invitation->token_hash)->toHaveLength(64)
        ->and($invitation->accepted_at)->toBeNull();

    Notification::assertSentOnDemand(OrganisationInvitationNotification::class);
});

test('the invitee accepts and joins with the invited roles', function () {
    $owner = User::factory()->create();
    $invitee = User::factory()->create(['email' => 'join@example.test']);
    $organisation = invitationOrganisationOwnedBy($owner, ['slug' => 'accept-acme']);

    $plainToken = 'plain-invitation-token-accept-01';
    OrganisationInvitation::query()->create([
        'organisation_id' => $organisation->getKey(),
        'email' => 'join@example.test',
        'roles' => [OrganisationRoleEnum::Admin->value],
        'token_hash' => hash('sha256', $plainToken),
        'invited_by_user_id' => $owner->getKey(),
        'expires_at' => now()->addDay(),
    ]);

    $this->actingAs($invitee)
        ->post(route('invitations.accept.store', ['token' => $plainToken]))
        ->assertRedirect(route('organisations.show', $organisation));

    $membership = OrganisationMembership::query()
        ->where('organisation_id', $organisation->getKey())
        ->where('user_id', $invitee->getKey())
        ->firstOrFail();

    expect($membership->roles)->toBe([OrganisationRoleEnum::Admin->value]);

    expect(
        OrganisationInvitation::query()
            ->where('token_hash', hash('sha256', $plainToken))
            ->value('accepted_at'),
    )->not->toBeNull();
});

test('a mismatched email cannot accept the invitation', function () {
    $owner = User::factory()->create();
    $otherUser = User::factory()->create(['email' => 'other@example.test']);
    $organisation = invitationOrganisationOwnedBy($owner, ['slug' => 'mismatch-acme']);

    $plainToken = 'plain-invitation-token-mismatch';
    OrganisationInvitation::query()->create([
        'organisation_id' => $organisation->getKey(),
        'email' => 'invitee@example.test',
        'roles' => [OrganisationRoleEnum::Member->value],
        'token_hash' => hash('sha256', $plainToken),
        'invited_by_user_id' => $owner->getKey(),
        'expires_at' => now()->addDay(),
    ]);

    $this->actingAs($otherUser)
        ->from(route('invitations.accept', ['token' => $plainToken]))
        ->post(route('invitations.accept.store', ['token' => $plainToken]))
        ->assertSessionHasErrors('token');

    expect(
        OrganisationMembership::query()
            ->where('organisation_id', $organisation->getKey())
            ->where('user_id', $otherUser->getKey())
            ->exists(),
    )->toBeFalse();
});

test('an owner can revoke a pending invitation', function () {
    $owner = User::factory()->create();
    $organisation = invitationOrganisationOwnedBy($owner, ['slug' => 'revoke-acme']);

    $invitation = OrganisationInvitation::query()->create([
        'organisation_id' => $organisation->getKey(),
        'email' => 'revoke@example.test',
        'roles' => [OrganisationRoleEnum::Member->value],
        'token_hash' => hash('sha256', 'revoke-token'),
        'invited_by_user_id' => $owner->getKey(),
        'expires_at' => now()->addDay(),
    ]);

    $this->actingAs($owner)
        ->delete(route('organisations.invitations.destroy', [$organisation, $invitation]))
        ->assertRedirect(route('organisations.invitations.index', $organisation));

    expect(OrganisationInvitation::query()->whereKey($invitation->getKey())->exists())->toBeFalse();
});

test('organisation invitations and settings views render for a member', function () {
    $owner = User::factory()->create();
    $organisation = invitationOrganisationOwnedBy($owner, ['slug' => 'views-acme']);

    $this->actingAs($owner)
        ->get(route('organisations.invitations.index', $organisation))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('organisations/invitations')
            ->where('view', 'invitations'));

    $this->actingAs($owner)
        ->get(route('organisations.settings', $organisation))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('organisations/settings')
            ->where('view', 'settings'));
});
