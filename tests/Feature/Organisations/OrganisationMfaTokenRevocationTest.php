<?php

declare(strict_types=1);

use App\Actions\RevokeOnPasswordChangeAction;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\OrganisationRoleEnum;
use App\Jobs\EndOrganisationMemberOidcSessionsJob;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;

/**
 * MFA-related token behaviour for #163: turning the requirement on, joining an already-required
 * organisation, password changes, and short token lifetimes.
 */
beforeEach(function () {
    config(['oidc.provider_issuer' => 'https://id.example.test']);

    $this->owner = User::factory()->create();
    $this->member = User::factory()->create();
    $this->organisation = createOrganisationWithOwner($this->owner, ['slug' => 'tightening-org']);
    addOrganisationMember($this->organisation, $this->member);

    $this->client = createOidcClient();
});

function addOrganisationMember(Organisation $organisation, User $member): void
{
    organisationMembershipFixture([
        'organisation_id' => $organisation->getKey(),
        'user_id' => $member->getKey(),
        'roles' => [OrganisationRoleEnum::Member->value],
    ]);
}

/**
 * Run the authorization code flow as `$user` and redeem the code.
 *
 * @return array{access_token: string, refresh_token: string, expires_in: int}
 */
function issueGrantForOrganisationMember(User $user, Client $client): array
{
    test()->actingAs($user);
    $pkce = pkcePair();
    $code = approveAuthorization($client, $pkce['challenge'], ['scope' => 'openid profile email qiick.orgs'])['code'];
    $response = redeemCode($client, $code, $pkce['verifier'])->assertOk();

    return [
        'access_token' => (string) $response->json('access_token'),
        'refresh_token' => (string) $response->json('refresh_token'),
        'expires_in' => (int) $response->json('expires_in'),
    ];
}

function refreshGrant(Client $client, string $refreshToken): TestResponse
{
    return test()->post('/oauth/token', [
        'grant_type' => 'refresh_token',
        'client_id' => $client->getKey(),
        'client_secret' => $client->plainSecret,
        'refresh_token' => $refreshToken,
    ]);
}

function setOrganisationMfaRequirement(User $owner, Organisation $organisation, bool $isMfaRequired): void
{
    // Named: an earlier bearer-token request of the test leaves `api` as the default guard.
    test()->actingAs($owner, 'web')
        ->put(route('organisations.update', $organisation), [
            'name' => $organisation->name,
            'slug' => $organisation->slug,
            'is_mfa_required' => $isMfaRequired ? '1' : '0',
        ])
        ->assertRedirect(route('organisations.settings', $organisation));
}

/**
 * The OIDC helpers leave a session identity behind; later bearer-token requests need it gone.
 */
function forgetAuthenticatedSession(): void
{
    app('auth')->forgetGuards();
    test()->flushSession();
}

test('turning on MFA revokes the members refresh and access tokens', function () {
    $tokens = issueGrantForOrganisationMember($this->member, $this->client);

    setOrganisationMfaRequirement($this->owner, $this->organisation, true);

    refreshGrant($this->client, $tokens['refresh_token'])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_grant');

    $this->withToken($tokens['access_token'])
        ->get('/oauth/userinfo')
        ->assertUnauthorized();
});

test('turning on MFA revokes the grants of the owner who turned it on too', function () {
    $tokens = issueGrantForOrganisationMember($this->owner, $this->client);

    setOrganisationMfaRequirement($this->owner, $this->organisation, true);

    refreshGrant($this->client, $tokens['refresh_token'])->assertStatus(400);
});

test('turning on MFA revokes an unredeemed authorization code of a member', function () {
    $this->actingAs($this->member);
    $pkce = pkcePair();
    $code = approveAuthorization($this->client, $pkce['challenge'])['code'];

    setOrganisationMfaRequirement($this->owner, $this->organisation, true);

    redeemCode($this->client, $code, $pkce['verifier'])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_grant');
});

test('turning on MFA leaves the tokens of other organisations and of outsiders alone', function () {
    $otherOwner = User::factory()->create();
    $otherMember = User::factory()->create();
    $otherOrganisation = createOrganisationWithOwner($otherOwner, ['slug' => 'other-org']);
    addOrganisationMember($otherOrganisation, $otherMember);
    $outsider = User::factory()->create();

    $otherMemberTokens = issueGrantForOrganisationMember($otherMember, $this->client);
    $outsiderTokens = issueGrantForOrganisationMember($outsider, $this->client);

    setOrganisationMfaRequirement($this->owner, $this->organisation, true);

    // userinfo first: a successful refresh rotates the pair and revokes the old access token.
    $this->withToken($otherMemberTokens['access_token'])
        ->get('/oauth/userinfo')
        ->assertOk();

    refreshGrant($this->client, $otherMemberTokens['refresh_token'])->assertOk();
    refreshGrant($this->client, $outsiderTokens['refresh_token'])->assertOk();
});

test('turning on MFA logs the revocation with counts and no token values', function () {
    $tokens = issueGrantForOrganisationMember($this->member, $this->client);

    setOrganisationMfaRequirement($this->owner, $this->organisation, true);

    $activity = Activity::query()
        ->where('event', 'organisation_member_tokens_revoked')
        ->sole();

    expect($activity->log_name)->toBe('organisations')
        ->and($activity->subject_type)->toBe($this->organisation->getMorphClass())
        ->and((string) $activity->subject_id)->toBe((string) $this->organisation->getKey())
        ->and((string) $activity->causer_id)->toBe((string) $this->owner->getKey())
        ->and($activity->properties->all())->toMatchArray([
            'revoked_access_token_count' => 1,
            'revoked_refresh_token_count' => 1,
            'revoked_authorization_code_count' => 0,
        ])
        ->and(json_encode($activity->properties))->not->toContain($tokens['refresh_token']);
});

test('the activity log page renders the revocation event', function () {
    setOrganisationMfaRequirement($this->owner, $this->organisation, true);

    $this->actingAs(instanceAdmin())
        ->get(route('admin.activity-logs.index', ['event' => 'organisation_member_tokens_revoked']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.event', 'organisation_member_tokens_revoked')
            ->where('activityLogs.data.0.event', 'organisation_member_tokens_revoked')
            ->where('activityLogs.data.0.subject.label', $this->organisation->name));
});

test('saving without turning MFA on revokes nothing', function (bool $isMfaRequiredBefore, bool $isMfaRequiredAfter) {
    $tokens = issueGrantForOrganisationMember($this->owner, $this->client);
    $this->organisation->forceFill(['is_mfa_required' => $isMfaRequiredBefore])->save();

    setOrganisationMfaRequirement($this->owner, $this->organisation, $isMfaRequiredAfter);

    refreshGrant($this->client, $tokens['refresh_token'])->assertOk();

    expect(Activity::query()->where('event', 'organisation_member_tokens_revoked')->exists())->toBeFalse();
})->with([
    'off stays off' => [false, false],
    'on is turned off' => [true, false],
]);

test('issue 163 five-step reproduction pins the step-up and the revoked grant', function () {
    $member = User::factory()->withTwoFactor()->create();
    addOrganisationMember($this->organisation, $member);
    $tokens = issueGrantForOrganisationMember($member, $this->client);
    forgetAuthenticatedSession();

    // 1. Before the toggle the token carries the organisation and userinfo accepts it.
    $this->withToken($tokens['access_token'])
        ->get('/oauth/userinfo')
        ->assertOk()
        ->assertJsonPath('orgs.0.slug', $this->organisation->slug);

    // 2. The owner turns on the requirement; existing grants are revoked.
    setOrganisationMfaRequirement($this->owner, $this->organisation, true);

    // 3. A password-only session is sent through the step-up gate at /oauth/authorize.
    $this->actingAs($member)
        ->get(authorizeUrl($this->client, pkcePair()['challenge'], [
            'scope' => 'openid profile email qiick.orgs',
        ]))
        ->assertRedirect(route('login'));
    forgetAuthenticatedSession();

    // 4. The issue expected a successful refresh; the revocation makes it fail instead.
    refreshGrant($this->client, $tokens['refresh_token'])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_grant')
        ->assertJsonPath('hint', 'Token has been revoked');

    // 5. The issue expected 200 from userinfo; the revoked access token is rejected too.
    $this->withToken($tokens['access_token'])
        ->get('/oauth/userinfo')
        ->assertUnauthorized();
});

test('joining an already-required organisation revokes earlier grants and queues back-channel logout', function () {
    Queue::fake();

    $member = User::factory()->withTwoFactor()->create();
    $requiredOrganisation = createOrganisationWithOwner($this->owner, ['slug' => 'already-required-org']);
    setOrganisationMfaRequirement($this->owner, $requiredOrganisation, true);

    $tokens = issueGrantForOrganisationMember($member, $this->client);
    forgetAuthenticatedSession();

    $this->withToken($tokens['access_token'])
        ->get('/oauth/userinfo')
        ->assertOk()
        ->assertJsonPath('orgs', []);

    sharedOrganisationFixture($this->owner, $member);
    $this->withoutToken()->actingAs($this->owner, 'web')
        ->post(route('organisations.members.store', $requiredOrganisation), [
            'user_id' => $member->getKey(),
            'roles' => [OrganisationRoleEnum::Member->value],
        ])
        ->assertRedirect(route('organisations.show', $requiredOrganisation));
    forgetAuthenticatedSession();

    $this->withToken($tokens['access_token'])
        ->get('/oauth/userinfo')
        ->assertUnauthorized();

    refreshGrant($this->client, $tokens['refresh_token'])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_grant');

    Queue::assertPushed(
        EndOrganisationMemberOidcSessionsJob::class,
        fn (EndOrganisationMemberOidcSessionsJob $job): bool => $job->userId === (int) $member->getKey(),
    );
});

test('joining an organisation without MFA leaves earlier grants intact', function () {
    Queue::fake();

    $member = User::factory()->create();
    $plainOrganisation = createOrganisationWithOwner($this->owner, ['slug' => 'plain-join-org']);

    $tokens = issueGrantForOrganisationMember($member, $this->client);
    forgetAuthenticatedSession();

    sharedOrganisationFixture($this->owner, $member);
    $this->actingAs($this->owner)
        ->post(route('organisations.members.store', $plainOrganisation), [
            'user_id' => $member->getKey(),
            'roles' => [OrganisationRoleEnum::Member->value],
        ])
        ->assertRedirect(route('organisations.show', $plainOrganisation));
    forgetAuthenticatedSession();

    $this->withToken($tokens['access_token'])->get('/oauth/userinfo')->assertOk();
    refreshGrant($this->client, $tokens['refresh_token'])->assertOk();

    Queue::assertNotPushed(EndOrganisationMemberOidcSessionsJob::class);
});

test('admin API membership create on an MFA organisation revokes the new members grants', function () {
    Queue::fake();

    $member = User::factory()->withTwoFactor()->create();
    $requiredOrganisation = createOrganisationWithOwner($this->owner, ['slug' => 'api-mfa-join']);
    setOrganisationMfaRequirement($this->owner, $requiredOrganisation, true);

    $tokens = issueGrantForOrganisationMember($member, $this->client);
    forgetAuthenticatedSession();

    ['plain' => $plain] = adminApiKey([ApiKeyScopeEnum::OrganisationsWrite->value]);

    $this->withToken($plain)
        ->postJson('/api/v1/organisations/'.$requiredOrganisation->id.'/memberships', [
            'user_id' => $member->subject,
            'roles' => [OrganisationRoleEnum::Member->value],
        ])
        ->assertCreated();

    refreshGrant($this->client, $tokens['refresh_token'])->assertStatus(400);
    Queue::assertPushed(
        EndOrganisationMemberOidcSessionsJob::class,
        fn (EndOrganisationMemberOidcSessionsJob $job): bool => $job->userId === (int) $member->getKey(),
    );
});

test('accepting an invitation to an MFA organisation revokes earlier grants', function () {
    Queue::fake();
    Notification::fake();

    $invitee = User::factory()->withTwoFactor()->create(['email' => 'mfa-invitee@example.test']);
    $requiredOrganisation = createOrganisationWithOwner($this->owner, ['slug' => 'invite-mfa-org']);
    setOrganisationMfaRequirement($this->owner, $requiredOrganisation, true);

    $tokens = issueGrantForOrganisationMember($invitee, $this->client);
    forgetAuthenticatedSession();

    $plainToken = 'mfa-invite-accept-token';
    OrganisationInvitation::query()->create([
        'organisation_id' => $requiredOrganisation->getKey(),
        'email' => 'mfa-invitee@example.test',
        'roles' => [OrganisationRoleEnum::Member->value],
        'token_hash' => hash('sha256', $plainToken),
        'invited_by_user_id' => $this->owner->getKey(),
        'expires_at' => now()->addDay(),
    ]);

    $this->actingAs($invitee)
        ->post(route('invitations.accept.store', ['token' => $plainToken]))
        ->assertRedirect();

    refreshGrant($this->client, $tokens['refresh_token'])->assertStatus(400);
    Queue::assertPushed(
        EndOrganisationMemberOidcSessionsJob::class,
        fn (EndOrganisationMemberOidcSessionsJob $job): bool => $job->userId === (int) $invitee->getKey(),
    );
});

test('joining an MFA organisation also revokes an unredeemed authorization code', function () {
    $member = User::factory()->withTwoFactor()->create();
    $requiredOrganisation = createOrganisationWithOwner($this->owner, ['slug' => 'code-mfa-join']);
    setOrganisationMfaRequirement($this->owner, $requiredOrganisation, true);

    $this->actingAs($member);
    $pkce = pkcePair();
    $code = approveAuthorization($this->client, $pkce['challenge'])['code'];
    forgetAuthenticatedSession();

    sharedOrganisationFixture($this->owner, $member);
    $this->actingAs($this->owner)
        ->post(route('organisations.members.store', $requiredOrganisation), [
            'user_id' => $member->getKey(),
            'roles' => [OrganisationRoleEnum::Member->value],
        ])
        ->assertRedirect(route('organisations.show', $requiredOrganisation));

    redeemCode($this->client, $code, $pkce['verifier'])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_grant');
});

test('changing a password from security settings revokes outstanding grants', function () {
    $tokens = issueGrantForOrganisationMember($this->member, $this->client);
    forgetAuthenticatedSession();

    $this->withToken($tokens['access_token'])->get('/oauth/userinfo')->assertOk();

    // The bearer request above leaves its token on the test client; the browser change sends none.
    $this->withoutToken()->withIdentityConfirmationFixture()->actingAs($this->member, 'web')
        ->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'a-new-password-1A!',
            'password_confirmation' => 'a-new-password-1A!',
        ])
        ->assertRedirect();
    forgetAuthenticatedSession();

    $this->withToken($tokens['access_token'])->get('/oauth/userinfo')->assertUnauthorized();
    refreshGrant($this->client, $tokens['refresh_token'])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_grant');
});

test('password reset revokes grants and ends every browser session', function () {
    Notification::fake();

    $tokens = issueGrantForOrganisationMember($this->member, $this->client);
    forgetAuthenticatedSession();

    $this->post(route('password.email'), ['email' => $this->member->email]);

    Notification::assertSentTo($this->member, ResetPassword::class, function (ResetPassword $notification) use ($tokens): bool {
        $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $this->member->email,
            'password' => 'reset-password-1A!',
            'password_confirmation' => 'reset-password-1A!',
        ])->assertRedirect(route('login'));

        forgetAuthenticatedSession();

        $this->withToken($tokens['access_token'])->get('/oauth/userinfo')->assertUnauthorized();
        refreshGrant($this->client, $tokens['refresh_token'])->assertStatus(400);

        return true;
    });
});

test('an admin setting a password revokes that users grants', function () {
    $admin = instanceAdmin();
    $tokens = issueGrantForOrganisationMember($this->member, $this->client);
    forgetAuthenticatedSession();

    $this->actingAs($admin)
        ->put(route('admin.users.update', $this->member), [
            'first_name' => $this->member->first_name,
            'last_name' => $this->member->last_name,
            'email' => $this->member->email,
            'password' => 'admin-set-password-1A!',
        ])
        ->assertRedirect(route('admin.users.index'));
    forgetAuthenticatedSession();

    refreshGrant($this->client, $tokens['refresh_token'])->assertStatus(400);
});

test('ldap password paths remain a no-op for token revocation', function () {
    $ldapUser = User::factory()->create([
        'ldap_guid' => (string) Str::uuid(),
        'ldap_dn' => 'cn=Directory Person,dc=local,dc=com',
    ]);

    expect($ldapUser->isLdapSourced())->toBeTrue();

    $tokens = issueGrantForOrganisationMember($ldapUser, $this->client);
    forgetAuthenticatedSession();

    app(RevokeOnPasswordChangeAction::class)->execute($ldapUser);

    $this->withToken($tokens['access_token'])->get('/oauth/userinfo')->assertOk();
    refreshGrant($this->client, $tokens['refresh_token'])->assertOk();
});

test('access tokens expire in one hour and refresh tokens in thirty days by default', function () {
    $tokens = issueGrantForOrganisationMember($this->member, $this->client);

    // Passport rounds expires_in to whole seconds; allow a one-second boundary slip.
    expect($tokens['expires_in'])->toBeGreaterThanOrEqual(3599)
        ->toBeLessThanOrEqual(3600)
        ->and(Passport::tokensExpireIn()->format('%y-%m-%d-%h-%i-%s'))->toBe('0-0-0-1-0-0')
        ->and(Passport::refreshTokensExpireIn()->format('%y-%m-%d-%h-%i-%s'))->toBe('0-0-30-0-0-0')
        ->and(config('oidc.access_token_ttl'))->toBe('PT1H')
        ->and(config('oidc.refresh_token_ttl'))->toBe('P30D');
});

test('a used refresh token is rejected on reuse', function () {
    $tokens = issueGrantForOrganisationMember($this->member, $this->client);

    $refreshed = refreshGrant($this->client, $tokens['refresh_token'])->assertOk();

    expect((int) $refreshed->json('expires_in'))->toBeGreaterThanOrEqual(3599)
        ->toBeLessThanOrEqual(3600);

    refreshGrant($this->client, $tokens['refresh_token'])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_grant');
});
