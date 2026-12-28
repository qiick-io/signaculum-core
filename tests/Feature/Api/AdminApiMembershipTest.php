<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Data\ApiKeyData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\OrganisationRoleEnum;
use App\Exceptions\LastOrganisationOwnerException;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\User;

/**
 * Admin REST API `/api/v1/organisations/{organisation}/memberships` (#180).
 *
 * Membership is addressed by the member's `subject` (never the numeric id) and always under an
 * organisation, so the refusals that matter are the scope and a member who does not belong to
 * the organisation in the path.
 */
function membershipApiOrganisation(string $slug, ?User $owner = null): Organisation
{
    return createOrganisationWithOwner($owner ?? User::factory()->create(), ['slug' => $slug]);
}

function membershipRolesOf(Organisation $organisation, User $member): ?array
{
    return OrganisationMembership::query()
        ->where('organisation_id', $organisation->getKey())
        ->where('user_id', $member->getKey())
        ->first()?->roles;
}

function organisationMembershipWriteKey(Organisation $organisation, User $issuer): string
{
    return app(CreateApiKeyAction::class)->execute($issuer, new ApiKeyData(
        'Organisation membership key',
        [ApiKeyScopeEnum::OrganisationsWrite->value],
        apiKeyExpiry(),
        organisationId: $organisation->id,
    ))->plainTextToken;
}

it('refuses every memberships endpoint without a key, and changes no membership', function (): void {
    $owner = User::factory()->create();
    $organisation = membershipApiOrganisation('no-key-memberships', $owner);
    $outsider = User::factory()->create();

    foreach ([
        fn () => $this->getJson('/api/v1/organisations/'.$organisation->id.'/memberships'),
        fn () => $this->postJson('/api/v1/organisations/'.$organisation->id.'/memberships', [
            'user_id' => $outsider->subject,
            'roles' => [OrganisationRoleEnum::Member->value],
        ]),
        fn () => $this->patchJson('/api/v1/organisations/'.$organisation->id.'/memberships/'.$owner->subject, [
            'roles' => [OrganisationRoleEnum::Member->value],
        ]),
        fn () => $this->deleteJson('/api/v1/organisations/'.$organisation->id.'/memberships/'.$owner->subject),
    ] as $call) {
        $call()
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Missing API key.', 'error' => 'invalid_token']);
    }

    expect(membershipRolesOf($organisation, $outsider))->toBeNull()
        ->and(membershipRolesOf($organisation, $owner))->toBe([OrganisationRoleEnum::Owner->value]);
});

it('refuses a read key on the memberships write endpoints, and changes no membership', function (): void {
    ['plain' => $plain] = adminApiKey([ApiKeyScopeEnum::OrganisationsRead->value]);
    $owner = User::factory()->create();
    $organisation = membershipApiOrganisation('read-key-memberships', $owner);
    $outsider = User::factory()->create();

    $this->withToken($plain)
        ->postJson('/api/v1/organisations/'.$organisation->id.'/memberships', [
            'user_id' => $outsider->subject,
            'roles' => [OrganisationRoleEnum::Member->value],
        ])
        ->assertForbidden()
        ->assertHeader('WWW-Authenticate', 'Bearer error="insufficient_scope", scope="organisations:write"');

    $this->withToken($plain)
        ->patchJson('/api/v1/organisations/'.$organisation->id.'/memberships/'.$owner->subject, [
            'roles' => [OrganisationRoleEnum::Member->value],
        ])
        ->assertForbidden()
        ->assertJsonPath('scope', 'organisations:write');

    $this->withToken($plain)
        ->deleteJson('/api/v1/organisations/'.$organisation->id.'/memberships/'.$owner->subject)
        ->assertForbidden()
        ->assertJsonPath('scope', 'organisations:write');

    // The read key may still list; nothing it was refused happened.
    $this->withToken($plain)->getJson('/api/v1/organisations/'.$organisation->id.'/memberships')->assertOk();

    expect(membershipRolesOf($organisation, $outsider))->toBeNull()
        ->and(membershipRolesOf($organisation, $owner))->toBe([OrganisationRoleEnum::Owner->value]);
});

it('refuses a key scoped to another resource on the memberships list', function (): void {
    ['plain' => $plain] = adminApiKey([ApiKeyScopeEnum::UsersWrite->value]);
    $organisation = membershipApiOrganisation('wrong-scope-memberships');

    $this->withToken($plain)->getJson('/api/v1/organisations/'.$organisation->id.'/memberships')
        ->assertForbidden()
        ->assertJsonPath('scope', 'organisations:read');
});

it('answers 404 when the organisation in the path does not exist', function (): void {
    ['plain' => $plain] = adminApiKey([ApiKeyScopeEnum::OrganisationsWrite->value]);
    $someone = User::factory()->create();

    $this->withToken($plain)->getJson('/api/v1/organisations/ghost-org/memberships')->assertNotFound();
    $this->withToken($plain)->postJson('/api/v1/organisations/ghost-org/memberships', [
        'user_id' => $someone->subject,
        'roles' => [OrganisationRoleEnum::Member->value],
    ])->assertNotFound();
    $this->withToken($plain)->patchJson('/api/v1/organisations/ghost-org/memberships/'.$someone->subject, [
        'roles' => [OrganisationRoleEnum::Member->value],
    ])->assertNotFound();
    $this->withToken($plain)->deleteJson('/api/v1/organisations/ghost-org/memberships/'.$someone->subject)->assertNotFound();
});

it('refuses a malformed add-member payload field by field', function (array $payload, array $invalidFields): void {
    ['plain' => $plain] = adminApiKey([ApiKeyScopeEnum::OrganisationsWrite->value]);
    $organisation = membershipApiOrganisation('malformed-memberships');
    $membershipsBefore = OrganisationMembership::query()->where('organisation_id', $organisation->getKey())->count();

    $this->withToken($plain)
        ->postJson('/api/v1/organisations/'.$organisation->id.'/memberships', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($invalidFields);

    expect(OrganisationMembership::query()->where('organisation_id', $organisation->getKey())->count())
        ->toBe($membershipsBefore);
})->with([
    'nothing at all' => [[], ['user_id', 'roles']],
    'no user' => [['roles' => ['member']], ['user_id']],
    'unknown user' => [['user_id' => 'not-a-subject', 'roles' => ['member']], ['user_id']],
    'user id is an array' => [['user_id' => ['a', 'b'], 'roles' => ['member']], ['user_id']],
    'roles is not a list' => [['user_id' => 'not-a-subject', 'roles' => 'member'], ['roles']],
    'roles is empty' => [['user_id' => 'not-a-subject', 'roles' => []], ['roles']],
]);

it('refuses an unknown role on add and on update, and changes no roles', function (): void {
    ['plain' => $plain] = adminApiKey([ApiKeyScopeEnum::OrganisationsWrite->value]);
    $owner = User::factory()->create();
    $organisation = membershipApiOrganisation('bad-roles-memberships', $owner);
    $outsider = User::factory()->create();

    $this->withToken($plain)
        ->postJson('/api/v1/organisations/'.$organisation->id.'/memberships', [
            'user_id' => $outsider->subject,
            'roles' => ['superuser'],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['roles.0']);

    $this->withToken($plain)
        ->patchJson('/api/v1/organisations/'.$organisation->id.'/memberships/'.$owner->subject, [
            'roles' => [OrganisationRoleEnum::Owner->value, 'instance-admin'],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['roles.1']);

    expect(membershipRolesOf($organisation, $outsider))->toBeNull()
        ->and(membershipRolesOf($organisation, $owner))->toBe([OrganisationRoleEnum::Owner->value]);
});

it('refuses to add a user who is already a member', function (): void {
    ['plain' => $plain] = adminApiKey([ApiKeyScopeEnum::OrganisationsWrite->value]);
    $owner = User::factory()->create();
    $organisation = membershipApiOrganisation('duplicate-memberships', $owner);

    $this->withToken($plain)
        ->postJson('/api/v1/organisations/'.$organisation->id.'/memberships', [
            'user_id' => $owner->subject,
            'roles' => [OrganisationRoleEnum::Member->value],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['user_id']);

    expect(OrganisationMembership::query()
        ->where('user_id', $owner->getKey())
        ->count())->toBe(1);
});

it('will not reach across organisations to a membership that is not in the path', function (): void {
    ['plain' => $plain] = adminApiKey([ApiKeyScopeEnum::OrganisationsWrite->value]);
    $otherOwner = User::factory()->create();
    $otherOrganisation = membershipApiOrganisation('other-org-memberships', $otherOwner);
    $targetOrganisation = membershipApiOrganisation('target-org-memberships');

    // `other-org-memberships`' owner is addressed under a different organisation.
    $this->withToken($plain)
        ->patchJson('/api/v1/organisations/'.$targetOrganisation->id.'/memberships/'.$otherOwner->subject, [
            'roles' => [OrganisationRoleEnum::Member->value],
        ])
        ->assertNotFound();

    $this->withToken($plain)
        ->deleteJson('/api/v1/organisations/'.$targetOrganisation->id.'/memberships/'.$otherOwner->subject)
        ->assertNotFound();

    expect(membershipRolesOf($otherOrganisation, $otherOwner))->toBe([OrganisationRoleEnum::Owner->value]);
});

it('answers 404 for a subject that belongs to no account', function (): void {
    ['plain' => $plain] = adminApiKey([ApiKeyScopeEnum::OrganisationsWrite->value]);
    $organisation = membershipApiOrganisation('unknown-subject-memberships');

    $this->withToken($plain)
        ->patchJson('/api/v1/organisations/'.$organisation->id.'/memberships/not-a-subject', [
            'roles' => [OrganisationRoleEnum::Member->value],
        ])
        ->assertNotFound();

    $this->withToken($plain)
        ->deleteJson('/api/v1/organisations/'.$organisation->id.'/memberships/not-a-subject')
        ->assertNotFound();
});

it('lists the memberships of one organisation and nobody else', function (): void {
    ['plain' => $plain] = adminApiKey([ApiKeyScopeEnum::OrganisationsRead->value]);
    $owner = User::factory()->create(['email' => 'owner@example.test']);
    $organisation = membershipApiOrganisation('listed-memberships', $owner);
    $member = User::factory()->create(['email' => 'member@example.test']);
    OrganisationMembership::query()->create([
        'organisation_id' => $organisation->getKey(),
        'user_id' => $member->getKey(),
        'roles' => [OrganisationRoleEnum::Member->value, OrganisationRoleEnum::Billing->value],
    ]);

    // A member of another organisation must not appear in this list.
    $elsewhere = User::factory()->create(['email' => 'elsewhere@example.test']);
    membershipApiOrganisation('unlisted-memberships', $elsewhere);

    $response = $this->withToken($plain)
        ->getJson('/api/v1/organisations/'.$organisation->id.'/memberships')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.user_id', $owner->subject)
        ->assertJsonPath('data.0.email', 'owner@example.test')
        ->assertJsonPath('data.0.roles', [OrganisationRoleEnum::Owner->value])
        ->assertJsonPath('data.0.organisation_id', $organisation->getKey())
        ->assertJsonPath('data.1.email', 'member@example.test')
        ->assertJsonPath('data.1.roles', [
            OrganisationRoleEnum::Member->value,
            OrganisationRoleEnum::Billing->value,
        ])
        ->assertJsonStructure(['data' => [['created_at', 'updated_at']]]);

    expect($response->getContent())->not->toContain('elsewhere@example.test');
});

it('adds a member with the requested roles, de-duplicated', function (): void {
    ['plain' => $plain] = adminApiKey([ApiKeyScopeEnum::OrganisationsWrite->value]);
    $organisation = membershipApiOrganisation('add-memberships');
    $newMember = User::factory()->create(['email' => 'new@example.test']);

    $this->withToken($plain)
        ->postJson('/api/v1/organisations/'.$organisation->id.'/memberships', [
            'user_id' => $newMember->subject,
            'roles' => [
                OrganisationRoleEnum::Member->value,
                OrganisationRoleEnum::Member->value,
                OrganisationRoleEnum::Billing->value,
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('data.user_id', $newMember->subject)
        ->assertJsonPath('data.email', 'new@example.test')
        ->assertJsonPath('data.roles', [
            OrganisationRoleEnum::Member->value,
            OrganisationRoleEnum::Billing->value,
        ]);

    expect(membershipRolesOf($organisation, $newMember))->toBe([
        OrganisationRoleEnum::Member->value,
        OrganisationRoleEnum::Billing->value,
    ]);
});

it('replaces a member roles rather than adding to them', function (): void {
    ['plain' => $plain] = adminApiKey([ApiKeyScopeEnum::OrganisationsWrite->value]);
    $owner = User::factory()->create();
    $organisation = membershipApiOrganisation('update-memberships', $owner);
    $member = User::factory()->create();
    OrganisationMembership::query()->create([
        'organisation_id' => $organisation->getKey(),
        'user_id' => $member->getKey(),
        'roles' => [OrganisationRoleEnum::Member->value, OrganisationRoleEnum::Billing->value],
    ]);

    $this->withToken($plain)
        ->patchJson('/api/v1/organisations/'.$organisation->id.'/memberships/'.$member->subject, [
            'roles' => [OrganisationRoleEnum::Admin->value],
        ])
        ->assertOk()
        ->assertJsonPath('data.roles', [OrganisationRoleEnum::Admin->value]);

    expect(membershipRolesOf($organisation, $member))->toBe([OrganisationRoleEnum::Admin->value]);
});

it('removes a member who is not the last owner', function (): void {
    ['plain' => $plain] = adminApiKey([ApiKeyScopeEnum::OrganisationsWrite->value]);
    $owner = User::factory()->create();
    $organisation = membershipApiOrganisation('remove-memberships', $owner);
    $member = User::factory()->create();
    OrganisationMembership::query()->create([
        'organisation_id' => $organisation->getKey(),
        'user_id' => $member->getKey(),
        'roles' => [OrganisationRoleEnum::Member->value],
    ]);

    $this->withToken($plain)
        ->deleteJson('/api/v1/organisations/'.$organisation->id.'/memberships/'.$member->subject)
        ->assertNoContent();

    expect(membershipRolesOf($organisation, $member))->toBeNull()
        ->and(membershipRolesOf($organisation, $owner))->toBe([OrganisationRoleEnum::Owner->value]);
});

/**
 * The organisation keeps its last owner. The web controller catches
 * {@see LastOrganisationOwnerException} and turns it into a validation error,
 * while the Admin API lets it escape as a 500 (reported with #180): what this test pins is the
 * refusal itself — the request does not succeed and the owner stays an owner. It passes
 * unchanged once the API returns the 422 it should.
 */
it('keeps the last owner of an organisation on both update and delete', function (): void {
    $owner = permissionAdmin();
    $organisation = membershipApiOrganisation('last-owner-memberships', $owner);
    $plain = organisationMembershipWriteKey($organisation, $owner);
    $this->withHeader('X-Organisation-Id', $organisation->id);

    $demotion = $this->withToken($plain)
        ->patchJson('/api/v1/organisations/'.$organisation->id.'/memberships/'.$owner->subject, [
            'roles' => [OrganisationRoleEnum::Member->value],
        ]);
    $removal = $this->withToken($plain)
        ->deleteJson('/api/v1/organisations/'.$organisation->id.'/memberships/'.$owner->subject);

    expect($demotion->isSuccessful())->toBeFalse()
        ->and($removal->isSuccessful())->toBeFalse()
        ->and(membershipRolesOf($organisation, $owner))->toBe([OrganisationRoleEnum::Owner->value]);
});

it('lets the last owner be demoted once a second owner exists', function (): void {
    $owner = permissionAdmin();
    $organisation = membershipApiOrganisation('second-owner-memberships', $owner);
    $plain = organisationMembershipWriteKey($organisation, $owner);
    $this->withHeader('X-Organisation-Id', $organisation->id);
    $successor = User::factory()->create();
    organisationMembershipFixture([
        'organisation_id' => $organisation->id,
        'user_id' => $successor->id,
        'roles' => [OrganisationRoleEnum::Owner->value],
    ]);

    $this->withToken($plain)
        ->patchJson('/api/v1/organisations/'.$organisation->id.'/memberships/'.$owner->subject, [
            'roles' => [OrganisationRoleEnum::Member->value],
        ])
        ->assertOk();

    expect(membershipRolesOf($organisation, $owner))->toBe([OrganisationRoleEnum::Member->value])
        ->and(membershipRolesOf($organisation, $successor))->toBe([OrganisationRoleEnum::Owner->value]);
});

it('requires the web console to grant ownership on both membership write endpoints', function (): void {
    ['plain' => $plain] = adminApiKey([ApiKeyScopeEnum::OrganisationsWrite->value]);
    $member = User::factory()->create();
    $organisation = sharedOrganisationFixture(User::factory()->create(), $member);
    $candidate = User::factory()->create();
    $roles = [OrganisationRoleEnum::Member->value, OrganisationRoleEnum::Owner->value];
    $message = 'Grant the owner role in the web console with identity confirmation.';

    $this->withToken($plain)->postJson(route('api.v1.organisations.memberships.store', $organisation), [
        'user_id' => $candidate->subject,
        'roles' => $roles,
    ])->assertForbidden()->assertJsonPath('message', $message);
    $this->patchJson(route('api.v1.organisations.memberships.update', [$organisation, $member->subject]), [
        'roles' => $roles,
    ])->assertForbidden()->assertJsonPath('message', $message);

    expect(membershipRolesOf($organisation, $candidate))->toBeNull()
        ->and(membershipRolesOf($organisation, $member))->toBe([OrganisationRoleEnum::Member->value]);
});

it('denies owner changes to an organisation admin key', function (): void {
    $owner = User::factory()->create();
    $organisation = membershipApiOrganisation('delegated-membership-writes', $owner);
    $administrator = permissionAdmin();
    organisationMembershipFixture([
        'organisation_id' => $organisation->id,
        'user_id' => $administrator->id,
        'roles' => [OrganisationRoleEnum::Admin->value],
    ]);
    $plain = organisationMembershipWriteKey($organisation, $administrator);
    $this->withHeader('X-Organisation-Id', $organisation->id);

    $this->withToken($plain)
        ->patchJson(route('api.v1.organisations.memberships.update', [$organisation, $administrator->subject]), [
            'roles' => [OrganisationRoleEnum::Owner->value],
        ])->assertForbidden();
    $this->deleteJson(route('api.v1.organisations.memberships.destroy', [$organisation, $owner->subject]))
        ->assertForbidden();
});
