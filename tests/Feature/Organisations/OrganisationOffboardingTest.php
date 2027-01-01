<?php

declare(strict_types=1);

use App\Actions\AddOrganisationMemberAction;
use App\Actions\CreateOrganisationAction;
use App\Actions\DeleteOrganisationAction;
use App\Actions\ReactivateUserAction;
use App\Data\OrganisationData;
use App\Enums\OrganisationRoleEnum;
use App\Enums\PrincipalTypeEnum;
use App\Enums\WebhookEventEnum;
use App\Jobs\EndOrganisationMemberOidcSessionsJob;
use App\Models\ApiKey;
use App\Models\ClientSession;
use App\Models\OidcSession;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\OrganisationMembership;
use App\Models\Principal;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Outbound\Models\WebhookDelivery;
use Spatie\Activitylog\Models\Activity;

/*
 * Deleting an organisation is an offboarding job, never a database CASCADE (knowledge:
 * laravel-access design §15.5, decision of 2026-11-23). Principals and audit rows stay as
 * evidence, so `principals.organisation_id` is restrict and the organisation is soft-deleted;
 * its slug stays taken, so nobody can take over a deleted organisation's identity.
 */

/**
 * An organisation created the way the app creates one, with a second member.
 *
 * @return array{organisation: Organisation, owner: User, member: User}
 */
function offboardingOrganisation(string $slug = 'offboarded-corp'): array
{
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $organisation = app(CreateOrganisationAction::class)->execute(new OrganisationData('Offboarded Corp', $slug), $owner);
    app(AddOrganisationMemberAction::class)->execute($organisation, $member, [OrganisationRoleEnum::Member->value]);

    return ['organisation' => $organisation, 'owner' => $owner, 'member' => $member];
}

test('the database refuses to delete an organisation that still has principals', function () {
    ['organisation' => $organisation] = offboardingOrganisation();

    expect(Principal::query()->where('organisation_id', $organisation->getKey())->count())->toBe(2);

    expect(fn () => DB::table('organisations')->where('id', $organisation->getKey())->delete())
        ->toThrow(QueryException::class);
});

test('deleting an organisation offboards it and keeps the evidence', function () {
    ['organisation' => $organisation, 'owner' => $owner] = offboardingOrganisation();
    OrganisationInvitation::query()->create([
        'organisation_id' => $organisation->getKey(),
        'email' => 'pending@example.test',
        'roles' => [OrganisationRoleEnum::Member->value],
        'token_hash' => hash('sha256', 'pending-token'),
        'invited_by_user_id' => $owner->getKey(),
        'expires_at' => now()->addDay(),
    ]);

    $this->actingAs($owner)
        ->delete(route('organisations.destroy', $organisation))
        ->assertRedirect(route('organisations.index'));

    $principals = Principal::query()->where('organisation_id', $organisation->getKey())->get();

    expect(Organisation::query()->whereKey($organisation->getKey())->exists())->toBeFalse()
        ->and(Organisation::withTrashed()->whereKey($organisation->getKey())->first()?->trashed())->toBeTrue()
        ->and(OrganisationMembership::query()->where('organisation_id', $organisation->getKey())->exists())->toBeFalse()
        ->and(OrganisationInvitation::query()->where('organisation_id', $organisation->getKey())->exists())->toBeFalse()
        ->and($principals)->toHaveCount(2)
        ->and($principals->every(fn (Principal $principal): bool => $principal->deactivated_at !== null))->toBeTrue()
        ->and($principals->every(fn (Principal $principal): bool => $principal->deactivation_reason === DeactivationReasonEnum::Offboarded))->toBeTrue()
        ->and(Activity::query()->where('event', 'organisation_deleted')->where('subject_id', $organisation->getKey())->exists())->toBeTrue();
});

test('offboarding deletes only the organisation settings and audits their count', function () {
    ['organisation' => $organisation, 'owner' => $owner] = offboardingOrganisation();
    $other = Organisation::factory()->create();

    foreach ([$organisation, $other] as $scopedOrganisation) {
        DB::table('settings')->insert([
            'scope' => 'organisation',
            'scope_id' => $scopedOrganisation->getKey(),
            'organisation_id' => $scopedOrganisation->getKey(),
            'group' => 'app',
            'key' => 'example',
            'value' => json_encode('private setting value', JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $revisionRow = ['organisation_key' => $organisation->getKey(), 'group' => 'app', 'revision' => 1];
    DB::table('settings_group_revisions')->insert([
        ['scope' => 'organisation', 'scope_id' => $organisation->getKey(), ...$revisionRow],
        ['scope' => 'user', 'scope_id' => $owner->subject, ...$revisionRow],
    ]);

    $this->actingAs($owner)->delete(route('organisations.destroy', $organisation))->assertRedirect();

    $audit = Activity::query()->where('event', 'organisation_settings_deleted')->sole();

    expect(DB::table('settings')->where('organisation_id', $organisation->getKey())->exists())->toBeFalse()
        ->and(DB::table('settings')->where('organisation_id', $other->getKey())->exists())->toBeTrue()
        // The organisation's own group moves past every revision read before; a member's row goes.
        ->and(DB::table('settings_group_revisions')->where('organisation_key', $organisation->getKey())->pluck('revision', 'scope')->all())->toEqual(['organisation' => 2])
        ->and($audit->organisation_id)->toBe($organisation->getKey())
        ->and($audit->properties?->get('deleted_count'))->toBe(1)
        ->and($audit->properties?->toJson())->not->toContain('private setting value');
});

test('deleting an organisation revokes the api keys its principals own', function () {
    ['organisation' => $organisation, 'owner' => $owner] = offboardingOrganisation();
    ['apiKey' => $apiKey] = adminApiKey();
    $ownerPrincipal = Principal::query()
        ->where('organisation_id', $organisation->getKey())
        ->where('user_id', $owner->getKey())
        ->sole();
    $apiKey->forceFill(['owner_principal_id' => $ownerPrincipal->getKey()])->save();

    $this->actingAs($owner)->delete(route('organisations.destroy', $organisation))->assertRedirect();

    expect(ApiKey::query()->whereKey($apiKey->getKey())->sole()->revoked_at)->not->toBeNull();
});

test('a deleted organisation keeps its slug taken', function () {
    ['organisation' => $organisation, 'owner' => $owner] = offboardingOrganisation('taken-forever');

    $this->actingAs($owner)->delete(route('organisations.destroy', $organisation))->assertRedirect();

    $this->actingAs(User::factory()->create())
        ->post(route('organisations.store'), ['name' => 'Impostor', 'slug' => 'taken-forever'])
        ->assertSessionHasErrors('slug');
});

test('removing a member deactivates their principal as offboarded', function () {
    ['organisation' => $organisation, 'owner' => $owner, 'member' => $member] = offboardingOrganisation();

    $this->actingAs($owner)
        ->delete(route('organisations.members.destroy', [$organisation, $member]))
        ->assertRedirect();

    $principal = Principal::query()
        ->where('organisation_id', $organisation->getKey())
        ->where('user_id', $member->getKey())
        ->where('type', PrincipalTypeEnum::User)
        ->sole();

    expect($principal->deactivated_at)->not->toBeNull()
        ->and($principal->deactivation_reason)->toBe(DeactivationReasonEnum::Offboarded);
});

test('an api key always has an owner principal, which cannot be deleted under it', function () {
    ['apiKey' => $apiKey] = adminApiKey();

    expect(fn () => DB::table('api_keys')->where('id', $apiKey->getKey())->update(['owner_principal_id' => null]))
        ->toThrow(QueryException::class);

    expect(fn () => DB::table('principals')->where('id', $apiKey->owner_principal_id)->delete())
        ->toThrow(QueryException::class);
});

/**
 * A redeemed authorization code grant (access + refresh token) for `$user`.
 *
 * @return array{access_token: string, refresh_token: string}
 */
function offboardingGrant(User $user, Client $client): array
{
    test()->actingAs($user);
    $pkce = pkcePair();
    $code = approveAuthorization($client, $pkce['challenge'], ['scope' => 'openid profile email qiick.orgs'])['code'];
    $response = redeemCode($client, $code, $pkce['verifier'])->assertOk();

    return [
        'access_token' => (string) $response->json('access_token'),
        'refresh_token' => (string) $response->json('refresh_token'),
    ];
}

// Members lose access at once, as the confirmation dialog says: their OAuth grants die and
// every relying party with a back-channel logout URI is told (as when the organisation
// turns MFA on, #163 / #174). Users outside the organisation keep theirs.
test('deleting an organisation revokes its members oauth grants and fans out back-channel logout', function () {
    ['organisation' => $organisation, 'owner' => $owner, 'member' => $member] = offboardingOrganisation();
    $outsider = User::factory()->create();
    $client = createOidcClient();
    $memberGrant = offboardingGrant($member, $client);
    $outsiderGrant = offboardingGrant($outsider, $client);

    Queue::fake();

    $this->actingAs($owner)->delete(route('organisations.destroy', $organisation))->assertRedirect();

    expect(Passport::token()->newQuery()->where('user_id', $member->getKey())->where('revoked', false)->exists())->toBeFalse()
        ->and(Passport::token()->newQuery()->where('user_id', $outsider->getKey())->where('revoked', false)->exists())->toBeTrue();

    $this->post('/oauth/token', [
        'grant_type' => 'refresh_token',
        'client_id' => $client->getKey(),
        'client_secret' => $client->plainSecret,
        'refresh_token' => $memberGrant['refresh_token'],
    ])->assertStatus(400);

    expect($outsiderGrant['refresh_token'])->not->toBe('');

    Queue::assertPushed(EndOrganisationMemberOidcSessionsJob::class, fn (EndOrganisationMemberOidcSessionsJob $job): bool => $job->userId === $member->getKey());
    Queue::assertPushed(EndOrganisationMemberOidcSessionsJob::class, fn (EndOrganisationMemberOidcSessionsJob $job): bool => $job->userId === $owner->getKey());
    Queue::assertNotPushed(EndOrganisationMemberOidcSessionsJob::class, fn (EndOrganisationMemberOidcSessionsJob $job): bool => $job->userId === $outsider->getKey());
});

// The same integration surface as removing one member: organisation.membership_changed with
// action `removed`, once per member.
test('deleting an organisation offboards members and sends one removal webhook each across batches', function () {
    ['organisation' => $organisation, 'owner' => $owner, 'member' => $member] = offboardingOrganisation();
    $additionalMembers = User::factory()->count(999)->create();
    $organisationId = $organisation->getKey();

    foreach ($additionalMembers->chunk(100) as $members) {
        DB::table('organisation_user')->insert($members->map(fn (User $user): array => [
            'organisation_id' => $organisationId,
            'user_id' => $user->getKey(),
            'public_id' => (string) Str::uuid(),
            'roles' => json_encode([OrganisationRoleEnum::Member->value], JSON_THROW_ON_ERROR),
        ])->all());
        DB::table('principals')->insert($members->map(fn (User $user): array => [
            'id' => (string) Str::uuid(),
            'organisation_id' => $organisationId,
            'user_id' => $user->getKey(),
            'type' => PrincipalTypeEnum::User->value,
            'name' => $user->name,
        ])->all());
    }

    existingWebhook(['events' => [WebhookEventEnum::OrganisationMembershipChanged->value]]);
    Queue::fake();

    $this->actingAs($owner)->delete(route('organisations.destroy', $organisation))->assertRedirect();

    $bodies = WebhookDelivery::query()
        ->where('event_type', WebhookEventEnum::OrganisationMembershipChanged->value)
        ->get()
        ->map(fn (WebhookDelivery $delivery): array => json_decode((string) $delivery->payload, true, flags: JSON_THROW_ON_ERROR)['data']);
    $expectedSubjects = [$owner->subject, $member->subject, ...$additionalMembers->pluck('subject')->all()];
    $principals = Principal::query()->where('organisation_id', $organisationId);

    expect($bodies->pluck('user_id')->all())->toEqualCanonicalizing($expectedSubjects)
        ->and($bodies->every(fn (array $data): bool => $data['organisation_id'] === $organisationId
            && $data['organisation_slug'] === $organisation->slug && $data['action'] === 'removed'))->toBeTrue()
        ->and($principals->count())->toBe(1001)
        ->and($principals->whereNotNull('deactivated_at')->where('deactivation_reason', DeactivationReasonEnum::Offboarded->value)->count())->toBe(1001)
        ->and(OrganisationMembership::query()->where('organisation_id', $organisationId)->exists())->toBeFalse();
});

// The deliveries are stored in the offboarding transaction (an outbox): a failure while storing
// them rolls the whole offboarding back, so a retry still finds the organisation and sends all.
test('a failure while storing the membership webhooks rolls the offboarding back', function () {
    ['organisation' => $organisation, 'owner' => $owner] = offboardingOrganisation();
    existingWebhook(['events' => [WebhookEventEnum::OrganisationMembershipChanged->value]]);
    $isStorageFailing = true;
    $storedDeliveries = 0;
    DB::beforeExecuting(function (string $query) use (&$isStorageFailing, &$storedDeliveries): void {
        if ($isStorageFailing && str_starts_with(strtolower(ltrim($query)), 'insert') && str_contains($query, 'webhook_deliveries') && ++$storedDeliveries === 2) {
            throw new RuntimeException('The delivery write failed.');
        }
    });

    expect(fn () => app(DeleteOrganisationAction::class)->execute($organisation))->toThrow(RuntimeException::class, 'The delivery write failed.');

    expect(Organisation::query()->whereKey($organisation->getKey())->exists())->toBeTrue()
        ->and(OrganisationMembership::query()->where('organisation_id', $organisation->getKey())->count())->toBe(2)
        ->and(WebhookDelivery::query()->count())->toBe(0);

    $isStorageFailing = false;
    $this->actingAs($owner)->delete(route('organisations.destroy', $organisation))->assertRedirect();

    expect(WebhookDelivery::query()->count())->toBe(2);
});

// A request that resolved the organisation before it was deleted must not add a member to it
// afterwards: membership writes lock the organisation row and refuse a deleted one.
test('a member cannot be added to an organisation deleted in the meantime', function () {
    ['organisation' => $organisation, 'owner' => $owner] = offboardingOrganisation();
    $staleOrganisation = Organisation::query()->findOrFail($organisation->getKey());
    $this->actingAs($owner)->delete(route('organisations.destroy', $organisation))->assertRedirect();

    expect(fn () => app(AddOrganisationMemberAction::class)->execute($staleOrganisation, User::factory()->create(), [OrganisationRoleEnum::Member->value]))
        ->toThrow(ValidationException::class);

    expect(OrganisationMembership::query()->where('organisation_id', $organisation->getKey())->exists())->toBeFalse();
});

// Defence in depth for rows left by a race before the lock existed: reactivating a user never
// revives their principal in a deleted organisation.
test('reactivating a user does not revive a principal of a deleted organisation', function () {
    ['organisation' => $organisation, 'owner' => $owner, 'member' => $member] = offboardingOrganisation();
    $this->actingAs($owner)->delete(route('organisations.destroy', $organisation))->assertRedirect();
    OrganisationMembership::query()->create([
        'organisation_id' => $organisation->getKey(),
        'user_id' => $member->getKey(),
        'roles' => [OrganisationRoleEnum::Member->value],
    ]);

    app(ReactivateUserAction::class)->execute($member);

    $principal = Principal::query()->where('organisation_id', $organisation->getKey())->where('user_id', $member->getKey())->sole();

    expect($principal->deactivated_at)->not->toBeNull()
        ->and($principal->deactivation_reason)->toBe(DeactivationReasonEnum::Offboarded);
});

test('deleting an organisation twice offboards it once', function () {
    ['organisation' => $organisation, 'owner' => $owner] = offboardingOrganisation();
    $staleOrganisation = Organisation::query()->findOrFail($organisation->getKey());

    app(DeleteOrganisationAction::class)->execute($organisation);
    app(DeleteOrganisationAction::class)->execute($staleOrganisation);

    expect(Activity::query()->where('event', 'organisation_deleted')->where('subject_id', $organisation->getKey())->count())->toBe(1);
});

// Offboarding touches only the deleted organisation: a member of another organisation keeps
// that membership and its active principal (their grants are revoked user-wide, as for MFA).
test('a member of two organisations keeps the other one when one is deleted', function () {
    ['organisation' => $deletedOrganisation, 'owner' => $owner, 'member' => $member] = offboardingOrganisation('deleted-corp');
    $otherOrganisation = app(CreateOrganisationAction::class)->execute(new OrganisationData('Other Corp', 'other-corp'), User::factory()->create());
    app(AddOrganisationMemberAction::class)->execute($otherOrganisation, $member, [OrganisationRoleEnum::Member->value]);

    $this->actingAs($owner)->delete(route('organisations.destroy', $deletedOrganisation))->assertRedirect();

    $otherPrincipal = Principal::query()->where('organisation_id', $otherOrganisation->getKey())->where('user_id', $member->getKey())->sole();

    expect(OrganisationMembership::query()->where('organisation_id', $otherOrganisation->getKey())->where('user_id', $member->getKey())->exists())->toBeTrue()
        ->and($otherPrincipal->deactivated_at)->toBeNull()
        ->and($otherPrincipal->deactivation_reason)->toBeNull();
});

// Back-channel logout is queued after commit: an offboarding that rolls back signs nobody out.
test('an offboarding that rolls back signs nobody out', function () {
    ['organisation' => $organisation, 'member' => $member] = offboardingOrganisation();
    $client = createOidcClient();
    $client->forceFill(['backchannel_logout_uri' => 'https://rp.example.test/backchannel-logout'])->save();
    OidcSession::query()->create([
        'user_id' => $member->getKey(),
        'laravel_session_id' => 'laravel-rollback-sid',
        'oidc_session_id' => 'rollback-sid',
    ]);
    ClientSession::query()->create([
        'user_id' => $member->getKey(),
        'client_id' => $client->getKey(),
        'oidc_session_id' => 'rollback-sid',
    ]);
    fakeWebhookNetwork(['rp.example.test' => ['93.184.216.34']]);
    Organisation::deleting(fn () => throw new RuntimeException('Simulated failure at the end of the offboarding.'));

    // The sync queue runs a job at once, or at commit when it is dispatched after commit; the
    // logout token is an HTTP call to the relying party, which no rollback can undo.
    expect(fn () => app(DeleteOrganisationAction::class)->execute($organisation))->toThrow(RuntimeException::class);

    Http::assertNothingSent();
    expect(Organisation::query()->whereKey($organisation->getKey())->exists())->toBeTrue();
});
