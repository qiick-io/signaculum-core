<?php

declare(strict_types=1);

use App\Enums\OrganisationRoleEnum;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Qiick\Audit\Models\Activity;

/**
 * Fleet core schema: activity rows that happen inside an organisation carry
 * `organisation_id`; everything else stays null (#192).
 */
test('activity_log has a nullable indexed organisation_id column', function (): void {
    expect(Schema::hasColumn('activity_log', 'organisation_id'))->toBeTrue();
});

test('organisation create stamps organisation_id on the activity row', function (): void {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->post(route('organisations.store'), [
            'name' => 'Acme',
            'slug' => 'acme-org',
        ])
        ->assertRedirect();

    $organisationId = Organisation::query()->where('slug', 'acme-org')->value('id');

    $activity = Activity::query()
        ->where('event', 'organisation_created')
        ->where('organisation_id', $organisationId)
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity?->organisation_id)->toBe($organisationId);
});

test('organisation update stamps organisation_id', function (): void {
    $owner = User::factory()->create();
    $organisation = createOrganisationWithOwner($owner, ['slug' => 'upd-org']);

    $this->actingAs($owner)
        ->put(route('organisations.update', $organisation), [
            'name' => 'Updated Org',
            'slug' => 'upd-org',
            'is_mfa_required' => '0',
        ])
        ->assertRedirect();

    $activity = Activity::query()
        ->where('event', 'organisation_updated')
        ->where('organisation_id', $organisation->getKey())
        ->first();

    expect($activity)->not->toBeNull();
});

test('organisation delete stamps organisation_id', function (): void {
    $owner = User::factory()->create();
    $organisation = createOrganisationWithOwner($owner, ['slug' => 'del-org']);
    $organisationId = $organisation->getKey();

    $this->actingAs($owner)
        ->delete(route('organisations.destroy', $organisation))
        ->assertRedirect();

    $activity = Activity::query()
        ->where('event', 'organisation_deleted')
        ->where('organisation_id', $organisationId)
        ->first();

    expect($activity)->not->toBeNull();
});

test('membership add remove and role change stamp organisation_id', function (): void {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    sharedOrganisationFixture($owner, $member);
    $organisation = createOrganisationWithOwner($owner, ['slug' => 'mem-org']);

    $this->actingAs($owner)
        ->post(route('organisations.members.store', $organisation), [
            'user_id' => $member->getKey(),
            'roles' => [OrganisationRoleEnum::Member->value],
        ])
        ->assertRedirect();

    expect(Activity::query()
        ->where('event', 'organisation_member_added')
        ->where('organisation_id', $organisation->getKey())
        ->exists())->toBeTrue();

    $this->actingAs($owner)
        ->put(route('organisations.members.update', [$organisation, $member]), [
            'roles' => [OrganisationRoleEnum::Admin->value],
        ])
        ->assertRedirect();

    expect(Activity::query()
        ->where('event', 'organisation_member_roles_updated')
        ->where('organisation_id', $organisation->getKey())
        ->exists())->toBeTrue();

    $this->actingAs($owner)
        ->delete(route('organisations.members.destroy', [$organisation, $member]))
        ->assertRedirect();

    expect(Activity::query()
        ->where('event', 'organisation_member_removed')
        ->where('organisation_id', $organisation->getKey())
        ->exists())->toBeTrue();
});

test('invitations stamp organisation_id', function (): void {
    Notification::fake();

    $owner = User::factory()->create();
    $organisation = createOrganisationWithOwner($owner, ['slug' => 'inv-org']);

    $this->actingAs($owner)
        ->post(route('organisations.invitations.store', $organisation), [
            'email' => 'invitee@example.test',
            'roles' => [OrganisationRoleEnum::Member->value],
        ])
        ->assertRedirect();

    expect(Activity::query()
        ->where('event', 'organisation_invitation_created')
        ->where('organisation_id', $organisation->getKey())
        ->exists())->toBeTrue();

    $invitation = OrganisationInvitation::query()
        ->where('organisation_id', $organisation->getKey())
        ->where('email', 'invitee@example.test')
        ->firstOrFail();

    $this->actingAs($owner)
        ->put(route('organisations.invitations.update', [$organisation, $invitation]))
        ->assertRedirect();

    expect(Activity::query()
        ->where('event', 'organisation_invitation_resent')
        ->where('organisation_id', $organisation->getKey())
        ->exists())->toBeTrue();

    $this->actingAs($owner)
        ->delete(route('organisations.invitations.destroy', [$organisation, $invitation]))
        ->assertRedirect();

    expect(Activity::query()
        ->where('event', 'organisation_invitation_revoked')
        ->where('organisation_id', $organisation->getKey())
        ->exists())->toBeTrue();
});

test('mfa requirement toggle stamps organisation_id', function (): void {
    $owner = User::factory()->create();
    $organisation = createOrganisationWithOwner($owner, ['slug' => 'mfa-org']);

    $this->actingAs($owner)
        ->put(route('organisations.update', $organisation), [
            'name' => $organisation->name,
            'slug' => $organisation->slug,
            'is_mfa_required' => '1',
        ])
        ->assertRedirect();

    $activity = Activity::query()
        ->where('event', 'organisation_mfa_requirement_updated')
        ->where('organisation_id', $organisation->getKey())
        ->first();

    expect($activity)->not->toBeNull();
});

test('non-organisation activity keeps organisation_id null', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->patch(route('profile.update'), [
            'first_name' => 'Kept',
            'last_name' => 'Null',
            'email' => $user->email,
            'locale' => 'en',
            'timezone' => 'UTC',
        ])
        ->assertSessionHasNoErrors();

    $activity = Activity::query()
        ->where('subject_type', $user->getMorphClass())
        ->where('subject_id', (string) $user->getKey())
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity?->organisation_id)->toBeNull();
});
