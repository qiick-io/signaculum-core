<?php

declare(strict_types=1);

use App\Enums\AuthenticationMethodEnum;
use App\Enums\OrganisationRoleEnum;
use App\Models\Client;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\User;
use App\Services\OidcSessionService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

/**
 * RFC 8628 device authorization grant (#64).
 */
test('discovery advertises the device authorization endpoint and grant', function () {
    config(['oidc.provider_issuer' => 'https://id.example.test']);

    $this->get('/.well-known/openid-configuration')
        ->assertOk()
        ->assertJsonFragment([
            'device_authorization_endpoint' => 'https://id.example.test/oauth/device/code',
        ])
        ->assertJsonFragment([
            'grant_types_supported' => [
                'authorization_code',
                'refresh_token',
                'client_credentials',
                'urn:ietf:params:oauth:grant-type:device_code',
            ],
        ]);
});

test('passport device code grant is enabled', function () {
    expect(Passport::$deviceCodeGrantEnabled)->toBeTrue()
        ->and(route('passport.device'))->toEndWith('/oauth/device')
        ->and(route('passport.device.code'))->toEndWith('/oauth/device/code');
});

test('a device client receives a device code and verification uri', function () {
    $client = deviceAuthorizationClient();

    $response = $this->postJson(route('passport.device.code'), [
        'client_id' => $client->getKey(),
        'scope' => 'openid profile',
    ]);

    $response->assertOk()
        ->assertJsonStructure([
            'device_code',
            'user_code',
            'verification_uri',
            'verification_uri_complete',
            'expires_in',
            'interval',
        ]);

    expect($response->json('verification_uri'))->toContain('/oauth/device')
        ->and($response->json('user_code'))->not->toBeEmpty();
});

test('a client without the device grant is refused', function () {
    $client = createOidcClient();

    $this->postJson(route('passport.device.code'), [
        'client_id' => $client->getKey(),
        'scope' => 'openid',
    ])->assertStatus(400);
});

test('the device user-code page is public', function () {
    $this->get(route('passport.device'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('oauth/device/user-code'));
});

test('an authenticated user can open the device consent screen with a valid user code', function () {
    $client = deviceAuthorizationClient();
    $user = User::factory()->create();

    $device = issueDeviceCode($client);

    $this->actingAs($user)
        ->get(route('passport.device.authorizations.authorize', ['user_code' => $device['user_code']]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('oauth/device/authorize')
            ->where('clientName', 'CLI device')
            ->has('scopes')
            ->has('authToken'));
});

test('admin can opt an application into device authorization', function () {
    $admin = User::factory()->instanceAdmin()->create();

    $this->actingAs($admin)
        ->post(route('admin.applications.store'), [
            'name' => 'TV app',
            'redirect_uris' => 'https://tv.example.test/callback',
            'is_confidential' => false,
            'is_first_party' => false,
            'is_client_credentials_enabled' => false,
            'is_device_authorization_enabled' => true,
            'is_pushed_authorization_required' => false,
        ])
        ->assertRedirect(route('admin.applications.index'));

    $application = Client::query()->where('name', 'TV app')->first();

    expect($application)->not->toBeNull()
        ->and($application->hasGrantType('urn:ietf:params:oauth:grant-type:device_code'))->toBeTrue();
});

test('approved device grant with openid returns an id_token from the approving session', function () {
    config(['oidc.provider_issuer' => 'https://id.example.test']);

    $client = deviceAuthorizationClient();
    $user = User::factory()->create(['email' => 'device@example.test']);

    Date::setTestNow('2026-11-17 10:00:00');
    $this->post('/login', ['email' => 'device@example.test', 'password' => 'password'])->assertRedirect();

    $expectedSid = session(OidcSessionService::SESSION_KEY);
    $expectedAuthTime = Date::parse('2026-11-17 10:00:00')->getTimestamp();

    expect($expectedSid)->toBeString()->not->toBeEmpty();

    $device = issueDeviceCode($client, 'openid profile');

    Date::setTestNow('2026-11-17 10:05:00');
    approveDeviceAuthorization($device['user_code']);

    $response = redeemDeviceCode($client, $device['device_code'])
        ->assertOk()
        ->assertJsonStructure(['token_type', 'expires_in', 'access_token', 'refresh_token', 'id_token']);

    $claims = verifiedIdToken($response->json('id_token'))->claims();
    $rawPayload = json_decode(base64_decode(strtr(explode('.', $response->json('id_token'))[1], '-_', '+/')), true);

    expect($claims->get('sub'))->toBe($user->subject)
        ->and($claims->get('auth_time'))->toBe($expectedAuthTime)
        ->and($claims->get('amr'))->toBe([AuthenticationMethodEnum::Password->value])
        ->and($claims->get('sid'))->toBe($expectedSid)
        ->and(array_key_exists('nonce', $rawPayload))->toBeFalse()
        ->and(array_key_exists('acr', $rawPayload))->toBeFalse();
});

test('token poll before approval returns authorization_pending', function () {
    $client = deviceAuthorizationClient();
    $device = issueDeviceCode($client);

    redeemDeviceCode($client, $device['device_code'])
        ->assertStatus(400)
        ->assertJson(['error' => 'authorization_pending']);
});

test('token poll faster than interval returns slow_down', function () {
    $client = deviceAuthorizationClient();
    $device = issueDeviceCode($client);

    redeemDeviceCode($client, $device['device_code'])
        ->assertStatus(400)
        ->assertJson(['error' => 'authorization_pending']);

    redeemDeviceCode($client, $device['device_code'])
        ->assertStatus(400)
        ->assertJson(['error' => 'slow_down']);
});

test('token poll after expiry returns expired_token', function () {
    $client = deviceAuthorizationClient();
    $device = issueDeviceCode($client);

    DB::table('oauth_device_codes')
        ->where('id', $device['device_code'])
        ->update(['expires_at' => Date::now()->subMinute()]);

    redeemDeviceCode($client, $device['device_code'])
        ->assertStatus(400)
        ->assertJson(['error' => 'expired_token']);
});

test('token poll after user denial returns access_denied', function () {
    $client = deviceAuthorizationClient();
    $user = User::factory()->create();
    $device = issueDeviceCode($client);

    $this->actingAs($user);
    approveDeviceAuthorization($device['user_code'], isApproved: false);

    redeemDeviceCode($client, $device['device_code'])
        ->assertStatus(401)
        ->assertJson(['error' => 'access_denied']);
});

test('device user-code and device-code endpoints are rate limited by oidc-device', function () {
    config(['oidc.rate_limits.device_per_minute' => 1]);

    $client = deviceAuthorizationClient();

    $this->postJson(route('passport.device.code'), [
        'client_id' => $client->getKey(),
        'scope' => 'openid',
    ])->assertOk();

    $this->postJson(route('passport.device.code'), [
        'client_id' => $client->getKey(),
        'scope' => 'openid',
    ])->assertStatus(429);

    // User-code entry shares the same named limiter (RFC 8628 §5.1).
    $this->get(route('passport.device'))->assertStatus(429);
});

test('a member without 2FA is sent to security before device authorization when the org requires MFA', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $organisation = createOrganisationWithOwner($owner, [
        'slug' => 'device-mfa-org',
        'is_mfa_required' => true,
    ]);

    OrganisationMembership::query()->create([
        'organisation_id' => $organisation->getKey(),
        'user_id' => $member->getKey(),
        'roles' => [OrganisationRoleEnum::Member->value],
    ]);

    $client = deviceAuthorizationClient();
    $device = issueDeviceCode($client);

    $this->actingAs($member)
        ->get(route('passport.device.authorizations.authorize', ['user_code' => $device['user_code']]))
        ->assertRedirect(route('security.edit'));

    expect(session('url.intended'))->toStartWith(url('/oauth/device/authorize'));
});

/**
 * A member of an organisation that does not require MFA yet, with the device consent
 * screen open. Returns the organisation so a test can switch the requirement on.
 *
 * @return array{organisation: Organisation, member: User, client: Client, device: array{device_code: string, user_code: string, interval: int}, auth_token: string}
 */
function memberWithOpenDeviceConsent(): array
{
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $organisation = createOrganisationWithOwner($owner, ['slug' => 'late-mfa-org']);

    OrganisationMembership::query()->create([
        'organisation_id' => $organisation->getKey(),
        'user_id' => $member->getKey(),
        'roles' => [OrganisationRoleEnum::Member->value],
    ]);

    $client = deviceAuthorizationClient();
    $device = issueDeviceCode($client);

    test()->actingAs($member)
        ->get(route('passport.device.authorizations.authorize', ['user_code' => $device['user_code']]))
        ->assertOk();

    return [
        'organisation' => $organisation,
        'member' => $member,
        'client' => $client,
        'device' => $device,
        'auth_token' => (string) session('authToken'),
    ];
}

test('approving a device is refused when the organisation requires MFA at the moment of approval', function () {
    ['organisation' => $organisation, 'client' => $client, 'device' => $device, 'auth_token' => $authToken] = memberWithOpenDeviceConsent();

    // The consent screen was opened before the requirement; approving is the consenting act.
    $organisation->update(['is_mfa_required' => true]);

    $this->post(route('passport.device.authorizations.approve'), ['auth_token' => $authToken])
        ->assertRedirect(route('security.edit'));

    expect(session('authToken'))->toBeNull()
        ->and(session('url.intended'))->toBe(route('passport.device'));

    // Refused, not denied: the device keeps polling until the user enrolls or the code expires.
    redeemDeviceCode($client, $device['device_code'])
        ->assertStatus(400)
        ->assertJson(['error' => 'authorization_pending']);
});

test('approving a device steps up an enrolled member whose session lacks a second factor once the org requires MFA', function () {
    $owner = User::factory()->create();
    $member = User::factory()->withTwoFactor()->create();
    $organisation = createOrganisationWithOwner($owner, ['slug' => 'late-device-step-up-org']);

    OrganisationMembership::query()->create([
        'organisation_id' => $organisation->getKey(),
        'user_id' => $member->getKey(),
        'roles' => [OrganisationRoleEnum::Member->value],
    ]);

    $this->actingAs($member);
    session([
        'oidc.authentication_subject' => (string) $member->getKey(),
        'oidc.authentication_methods' => [AuthenticationMethodEnum::Password->value],
    ]);

    $client = deviceAuthorizationClient();
    $device = issueDeviceCode($client);

    $this->get(route('passport.device.authorizations.authorize', ['user_code' => $device['user_code']]))
        ->assertOk();

    $authToken = (string) session('authToken');

    $organisation->update(['is_mfa_required' => true]);

    // Enrolled but `amr` proves no second factor (#131): step up instead of enrolment.
    $this->post(route('passport.device.authorizations.approve'), ['auth_token' => $authToken])
        ->assertRedirect('/login');

    // The gate points the step-up at code entry, not at a rebuilt `/oauth/authorize` URL
    // (RFC 8628 keeps the authorization request on the device). Laravel's guest redirect
    // then overwrites `url.intended` for a POST, as it already does for consent approval.
    expect(auth()->check())->toBeFalse();

    redeemDeviceCode($client, $device['device_code'])
        ->assertStatus(400)
        ->assertJson(['error' => 'authorization_pending']);
});

test('a member who must enroll MFA can still deny a device', function () {
    ['organisation' => $organisation, 'client' => $client, 'device' => $device, 'auth_token' => $authToken] = memberWithOpenDeviceConsent();

    $organisation->update(['is_mfa_required' => true]);

    $this->delete(route('passport.device.authorizations.deny'), ['auth_token' => $authToken])
        ->assertRedirect()
        ->assertRedirectToRoute('passport.device');

    redeemDeviceCode($client, $device['device_code'])
        ->assertStatus(401)
        ->assertJson(['error' => 'access_denied']);
});

test('the device code-entry page sends a member without MFA to security when the org requires it', function () {
    ['organisation' => $organisation] = memberWithOpenDeviceConsent();

    $organisation->update(['is_mfa_required' => true]);

    $this->get(route('passport.device'))->assertRedirect(route('security.edit'));
});

test('user codes are 8 characters from a 20-letter alphabet (RFC 8628 §6.1, about 34.6 bits)', function () {
    $client = deviceAuthorizationClient();

    foreach (range(1, 5) as $attempt) {
        expect(issueDeviceCode($client)['user_code'])->toMatch('/^[BCDFGHJKLMNPQRSTVWXZ]{4}-?[BCDFGHJKLMNPQRSTVWXZ]{4}$/');
    }
});

test('user-code entry is rate limited per signed-in user across IP addresses (RFC 8628 §5.1)', function () {
    config(['oidc.rate_limits.device_per_minute' => 2]);

    $user = User::factory()->create();

    foreach (['198.51.100.1', '198.51.100.2'] as $ipAddress) {
        $this->actingAs($user)
            ->withServerVariables(['REMOTE_ADDR' => $ipAddress])
            ->get(route('passport.device.authorizations.authorize', ['user_code' => 'BCDFGHJK']))
            ->assertRedirect(route('passport.device'));
    }

    $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => '198.51.100.3'])
        ->get(route('passport.device.authorizations.authorize', ['user_code' => 'BCDFGHJK']))
        ->assertStatus(429);
});

test('a device code issued to one client cannot be exchanged by another', function () {
    $issuingClient = deviceAuthorizationClient();
    $otherClient = deviceAuthorizationClient();
    $device = issueDeviceCode($issuingClient);

    $this->actingAs(User::factory()->create());
    approveDeviceAuthorization($device['user_code']);

    redeemDeviceCode($otherClient, $device['device_code'])
        ->assertStatus(400)
        ->assertJson(['error' => 'invalid_request']);

    // The rightful client still gets its tokens: the failed attempt consumed nothing.
    redeemDeviceCode($issuingClient, $device['device_code'])->assertOk();
});

test('an approved device code is single use', function () {
    $client = deviceAuthorizationClient();
    $device = issueDeviceCode($client);

    $this->actingAs(User::factory()->create());
    approveDeviceAuthorization($device['user_code']);

    redeemDeviceCode($client, $device['device_code'])->assertOk();

    redeemDeviceCode($client, $device['device_code'])
        ->assertStatus(400)
        ->assertJson(['error' => 'invalid_grant']);
});

test('an approved device code past its expiry cannot be exchanged', function () {
    $client = deviceAuthorizationClient();
    $device = issueDeviceCode($client);

    $this->actingAs(User::factory()->create());
    approveDeviceAuthorization($device['user_code']);

    // league compares against time(), so move the stored expiry rather than the test clock.
    DB::table('oauth_device_codes')
        ->where('id', $device['device_code'])
        ->update(['expires_at' => Date::now()->subSecond()]);

    redeemDeviceCode($client, $device['device_code'])
        ->assertStatus(400)
        ->assertJson(['error' => 'expired_token']);
});

test('a denial cannot be overturned by a consent screen that was already open elsewhere', function () {
    $client = deviceAuthorizationClient();
    $device = issueDeviceCode($client);
    $denyingUser = User::factory()->create();
    $approvingUser = User::factory()->create();

    // Two browsers open the consent screen for the same user code before either decides.
    $this->actingAs($denyingUser)
        ->get(route('passport.device.authorizations.authorize', ['user_code' => $device['user_code']]))
        ->assertOk();
    $denyingSession = ['authToken' => session('authToken'), 'deviceCode' => session('deviceCode')];

    $this->actingAs($approvingUser)
        ->get(route('passport.device.authorizations.authorize', ['user_code' => $device['user_code']]))
        ->assertOk();
    $approvingSession = ['authToken' => session('authToken'), 'deviceCode' => session('deviceCode')];

    $this->actingAs($denyingUser)
        ->withSession($denyingSession)
        ->delete(route('passport.device.authorizations.deny'), ['auth_token' => $denyingSession['authToken']])
        ->assertRedirect();

    $this->actingAs($approvingUser)
        ->withSession($approvingSession)
        ->post(route('passport.device.authorizations.approve'), ['auth_token' => $approvingSession['authToken']])
        ->assertStatus(400);

    redeemDeviceCode($client, $device['device_code'])
        ->assertStatus(401)
        ->assertJson(['error' => 'access_denied']);
});

// RFC 9700 §2.2.2 and §4.14.2: device clients are usually public, so their rotated refresh tokens need reuse detection.
test('reusing a rotated device refresh token revokes its token family', function () {
    $deviceTokens = deviceTokenFamily($this);

    refreshTokens($this, $deviceTokens['issued']['refresh_token'])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_grant');

    assertDeviceFamilyRevoked($this, $deviceTokens['refreshed']);
});

test('a device refresh token reused after a purge still revokes its family', function () {
    $deviceTokens = deviceTokenFamily($this);

    $this->artisan('passport:purge')->assertSuccessful();

    refreshTokens($this, $deviceTokens['issued']['refresh_token'])->assertStatus(400);

    assertDeviceFamilyRevoked($this, $deviceTokens['refreshed']);
});

test('a device token family with no usable token left is purged whole', function () {
    deviceTokenFamily($this);
    ageTokenRows(30 + 8);

    $this->artisan('passport:purge')->assertSuccessful();

    expect(Passport::deviceCode()->newQuery()->count())->toBe(0)
        ->and(Passport::token()->newQuery()->count())->toBe(0)
        ->and(Passport::refreshToken()->newQuery()->count())->toBe(0);
});

// RFC 6749 §4.1.2 and RFC 9700 §4.5, applied to the device code: a redeemed code presented again has leaked.
test('replaying a redeemed device code revokes its token family', function () {
    $deviceTokens = deviceTokenFamily($this);

    redeemDeviceCode($this->client, $deviceTokens['device_code'])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_grant');

    assertDeviceFamilyRevoked($this, $deviceTokens['refreshed']);
});

test('polling a device code that is not approved yet leaves it redeemable', function () {
    $this->client = deviceAuthorizationClient();
    $this->actingAs(User::factory()->create());
    $device = issueDeviceCode($this->client);

    redeemDeviceCode($this->client, $device['device_code'])->assertStatus(400)->assertJsonPath('error', 'authorization_pending');

    approveDeviceAuthorization($device['user_code']);

    $accessToken = redeemDeviceCode($this->client, $device['device_code'])->assertOk()->json('access_token');
    app('auth')->forgetGuards();

    $this->withToken($accessToken)->getJson('/oauth/userinfo')->assertOk();
});
