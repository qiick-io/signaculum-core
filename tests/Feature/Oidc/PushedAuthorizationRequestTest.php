<?php

declare(strict_types=1);

use App\Enums\AuthenticationMethodEnum;
use App\Enums\OrganisationRoleEnum;
use App\Models\Client;
use App\Models\OrganisationMembership;
use App\Models\PushedAuthorizationRequest;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Schema;

/**
 * RFC 9126 Pushed Authorization Requests (PAR).
 *
 * Clients push the authorization request to `POST /oauth/par`, receive a
 * single-use `request_uri`, then call `/oauth/authorize` with only
 * `client_id` + `request_uri`. Request Objects (`request`) stay unsupported.
 */
beforeEach(function (): void {
    $this->client = createOidcClient();
    $this->pkce = pkcePair();
});

/**
 * @param  array<string, string|null>  $overrides
 * @return array<string, string>
 */
function parPayload(array $overrides = []): array
{
    $parameters = array_filter([
        'response_type' => 'code',
        'client_id' => test()->client->getKey(),
        'client_secret' => test()->client->plainSecret,
        'redirect_uri' => TEST_REDIRECT_URI,
        'scope' => 'openid profile email',
        'state' => 'state-123',
        'nonce' => 'nonce-456',
        'code_challenge' => test()->pkce['challenge'],
        'code_challenge_method' => 'S256',
        ...$overrides,
    ], fn (?string $value): bool => $value !== null);

    /** @var array<string, string> $parameters */
    return $parameters;
}

test('PAR rows live in signaculum_pushed_authorization_requests not the oauth_ name', function (): void {
    expect(Schema::hasTable('signaculum_pushed_authorization_requests'))->toBeTrue()
        ->and(Schema::hasTable('oauth_pushed_authorization_requests'))->toBeFalse()
        ->and((new PushedAuthorizationRequest)->getTable())->toBe('signaculum_pushed_authorization_requests');
});

test('PAR request URIs are case exact in storage', function () {
    foreach (['urn:ietf:params:oauth:request_uri:UPPER', 'urn:ietf:params:oauth:request_uri:upper'] as $uri) {
        PushedAuthorizationRequest::query()->create([
            'request_uri' => $uri,
            'client_id' => $this->client->getKey(),
            'parameters' => [],
            'expires_at' => now()->addMinute(),
        ]);
    }

    expect(PushedAuthorizationRequest::query()->where('request_uri', 'urn:ietf:params:oauth:request_uri:UPPER')->sole()->request_uri)
        ->toBe('urn:ietf:params:oauth:request_uri:UPPER');
});

test('model:prune deletes spent and expired PAR rows and keeps live ones', function (): void {
    $liveRequestUri = $this->post('/oauth/par', parPayload())->json('request_uri');
    $expiredRequestUri = $this->post('/oauth/par', parPayload(['state' => 'state-expired']))->json('request_uri');
    $spentRequestUri = $this->post('/oauth/par', parPayload(['state' => 'state-spent']))->json('request_uri');

    PushedAuthorizationRequest::query()
        ->where('request_uri', $expiredRequestUri)
        ->update(['expires_at' => Date::now()->subMinute()]);

    PushedAuthorizationRequest::query()
        ->where('request_uri', $spentRequestUri)
        ->update(['used_at' => Date::now()->subSecond()]);

    $this->artisan('model:prune', ['--model' => PushedAuthorizationRequest::class])
        ->assertSuccessful();

    expect(PushedAuthorizationRequest::query()->pluck('request_uri')->all())->toBe([$liveRequestUri]);
});

test('discovery advertises the PAR endpoint and leaves require_pushed false', function () {
    config(['oidc.provider_issuer' => 'https://id.example.test']);

    $document = $this->getJson('/.well-known/openid-configuration')->json();

    expect($document['pushed_authorization_request_endpoint'])->toBe('https://id.example.test/oauth/par')
        ->and($document['require_pushed_authorization_requests'])->toBeFalse()
        ->and($document['request_parameter_supported'])->toBeFalse()
        ->and($document['request_uri_parameter_supported'])->toBeFalse();
});

test('PAR accepts a valid pushed authorization request and returns a request_uri', function () {
    $response = $this->post('/oauth/par', parPayload())
        ->assertCreated()
        ->assertHeaderContains('Cache-Control', 'no-cache')
        ->assertHeaderContains('Cache-Control', 'no-store')
        ->assertJsonStructure(['request_uri', 'expires_in']);

    $requestUri = $response->json('request_uri');

    expect($requestUri)->toStartWith('urn:ietf:params:oauth:request_uri:')
        ->and($response->json('expires_in'))->toBe((int) config('oidc.par_expires_in'))
        ->and(PushedAuthorizationRequest::query()->where('request_uri', $requestUri)->exists())->toBeTrue();
});

test('PAR authenticates confidential clients with HTTP Basic like the token endpoint', function () {
    $payload = parPayload(['client_secret' => null]);

    $this->withBasicAuth((string) $this->client->getKey(), (string) $this->client->plainSecret)
        ->post('/oauth/par', $payload)
        ->assertCreated();
});

test('PAR authenticates public clients with client_id alone', function () {
    $publicClient = createOidcClient(isConfidential: false);
    $payload = parPayload([
        'client_id' => (string) $publicClient->getKey(),
        'client_secret' => null,
    ]);

    $this->post('/oauth/par', $payload)->assertCreated();
});

test('PAR refuses a wrong client secret as invalid_client', function () {
    $this->post('/oauth/par', parPayload(['client_secret' => 'wrong-secret']))
        ->assertUnauthorized()
        ->assertJsonPath('error', 'invalid_client');
});

test('PAR refuses a body client_id that does not match the authenticated client', function () {
    $otherClient = createOidcClient();

    $this->post('/oauth/par', parPayload([
        'client_id' => (string) $otherClient->getKey(),
    ]))->assertUnauthorized()
        ->assertJsonPath('error', 'invalid_client');
});

test('PAR validates PKCE S256 before storing the request', function () {
    $this->post('/oauth/par', parPayload([
        'code_challenge' => null,
        'code_challenge_method' => null,
    ]))->assertStatus(400)
        ->assertJsonPath('error', 'invalid_request');

    expect(PushedAuthorizationRequest::query()->count())->toBe(0);
});

test('PAR validates nonce for openid before storing the request', function () {
    $this->post('/oauth/par', parPayload(['nonce' => null]))
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_request');

    expect(PushedAuthorizationRequest::query()->count())->toBe(0);
});

test('PAR refuses a nonce longer than the authorization code schema before storing it', function () {
    $this->post('/oauth/par', parPayload(['nonce' => str_repeat('n', 300)]))
        ->assertBadRequest()
        ->assertJsonPath('error', 'invalid_request');

    expect(PushedAuthorizationRequest::query()->count())->toBe(0);
});

test('PAR refuses an unregistered remote redirect before storing the request', function () {
    $this->post('/oauth/par', parPayload([
        'redirect_uri' => 'https://attacker.example.test/callback',
    ]))->assertStatus(400)
        ->assertJsonPath('error', 'invalid_request');

    expect(PushedAuthorizationRequest::query()->count())->toBe(0);
});

test('PAR preserves the requested HTTP loopback port through consent', function (): void {
    $this->client->update(['redirect_uris' => ['http://localhost:3000/cb']]);
    $redirectUri = 'http://localhost:49152/cb';
    $requestUri = $this->post('/oauth/par', parPayload(['redirect_uri' => $redirectUri]))
        ->assertCreated()->json('request_uri');

    $this->actingAs(User::factory()->create());
    $this->get(pushedAuthorizeUrl((string) $this->client->getKey(), $requestUri))->assertOk();

    $approval = $this->post('/oauth/authorize', ['auth_token' => session('authToken')])->assertRedirect();
    expect(redirectQuery($approval->headers->get('Location'), $redirectUri.'?'))->toHaveKey('code');
});

test('authorize, PAR and early errors refuse redirects outside the registration', function (string $registeredUri, string $redirectUri): void {
    $this->client->update(['redirect_uris' => [$registeredUri]]);

    $this->post('/oauth/par', parPayload(['redirect_uri' => $redirectUri]))
        ->assertBadRequest()->assertJsonPath('error', 'invalid_request')->assertHeaderMissing('Location');
    expect(PushedAuthorizationRequest::query()->exists())->toBeFalse();

    $this->actingAs(User::factory()->create());
    $this->get(authorizeUrl($this->client, $this->pkce['challenge'], ['redirect_uri' => $redirectUri]))
        ->assertUnauthorized()->assertHeaderMissing('Location');
    $this->get(authorizeUrl($this->client, $this->pkce['challenge'], [
        'redirect_uri' => $redirectUri,
        'request_uri' => 'https://app.example.test/request',
    ]))->assertUnauthorized()->assertHeaderMissing('Location');
})->with([
    'path' => ['http://localhost/cb', 'http://localhost:49152/other'],
    'query' => ['http://localhost/cb?value=1', 'http://localhost:49152/cb?value=2'],
    'empty query' => ['http://127.0.0.1/cb', 'http://127.0.0.1:49152/cb?'],
    'host' => ['http://localhost/cb', 'http://127.0.0.1:49152/cb'],
    'scheme' => ['http://localhost/cb', 'https://localhost:49152/cb'],
    'HTTPS loopback port' => ['https://localhost/cb', 'https://localhost:49152/cb'],
    'remote port' => ['https://app.example.test/cb', 'https://app.example.test:49152/cb'],
    'userinfo' => ['http://localhost/cb', 'http://user:pass@localhost:49152/cb'],
    'at sign in authority' => ['http://localhost/cb', 'http://localhost:49152@app.example.test/cb'],
    'backslash in authority' => ['http://localhost/cb', 'http://localhost:49152\\cb'],
    'encoded host' => ['http://127.0.0.1/cb', 'http://%31%32%37.0.0.1:49152/cb'],
]);

test('PAR refuses an unknown scope before storing the request', function () {
    $this->post('/oauth/par', parPayload(['scope' => 'openid admin']))
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_scope');

    expect(PushedAuthorizationRequest::query()->count())->toBe(0);
});

test('PAR refuses request_uri in the pushed body', function () {
    $this->post('/oauth/par', parPayload([
        'request_uri' => 'urn:ietf:params:oauth:request_uri:nested',
    ]))->assertStatus(400)
        ->assertJsonPath('error', 'invalid_request');
});

test('PAR refuses the OIDC request parameter in the pushed body', function () {
    $this->post('/oauth/par', parPayload([
        'request' => 'eyJhbGciOiJub25lIn0.e30.',
    ]))->assertStatus(400)
        ->assertJsonPath('error', 'invalid_request');
});

test('authorize accepts client_id and a PAR request_uri and issues a code', function () {
    $requestUri = $this->post('/oauth/par', parPayload())->json('request_uri');

    $this->actingAs(User::factory()->create());

    $query = approveAuthorization($this->client, $this->pkce['challenge'], [
        'response_type' => null,
        'redirect_uri' => null,
        'scope' => null,
        'state' => null,
        'nonce' => null,
        'code_challenge' => null,
        'code_challenge_method' => null,
        'request_uri' => $requestUri,
    ]);

    expect($query)->toHaveKey('code')
        ->and($query['state'])->toBe('state-123');
});

test('authorize ignores extra parameters when a PAR request_uri is used', function () {
    $requestUri = $this->post('/oauth/par', parPayload())->json('request_uri');

    $this->actingAs(User::factory()->create());

    $query = approveAuthorization($this->client, $this->pkce['challenge'], [
        'response_type' => null,
        'redirect_uri' => null,
        'scope' => null,
        'state' => 'attacker-state',
        'nonce' => 'attacker-nonce',
        'code_challenge' => null,
        'code_challenge_method' => null,
        'request_uri' => $requestUri,
    ]);

    expect($query['state'])->toBe('state-123')
        ->and($query)->toHaveKey('code');
});

test('authorize rejects a PAR request_uri bound to another client', function () {
    $requestUri = $this->post('/oauth/par', parPayload())->json('request_uri');
    $otherClient = createOidcClient();

    $this->actingAs(User::factory()->create());

    $response = $this->get('/oauth/authorize?'.http_build_query([
        'client_id' => $otherClient->getKey(),
        'request_uri' => $requestUri,
    ]));

    expect($response->getStatusCode())->toBe(400)
        ->and($response->json('error'))->toBe('invalid_request')
        ->and((string) $response->headers->get('Location'))->toBe('');
});

test('authorize rejects an expired PAR request_uri', function () {
    $requestUri = $this->post('/oauth/par', parPayload())->json('request_uri');

    PushedAuthorizationRequest::query()
        ->where('request_uri', $requestUri)
        ->update(['expires_at' => Date::now()->subMinute()]);

    $this->actingAs(User::factory()->create());

    $this->get('/oauth/authorize?'.http_build_query([
        'client_id' => $this->client->getKey(),
        'request_uri' => $requestUri,
    ]))->assertStatus(400)
        ->assertJsonPath('error', 'invalid_request');
});

test('authorize rejects a reused PAR request_uri', function () {
    $requestUri = $this->post('/oauth/par', parPayload())->json('request_uri');

    $this->actingAs(User::factory()->create());

    approveAuthorization($this->client, $this->pkce['challenge'], [
        'response_type' => null,
        'redirect_uri' => null,
        'scope' => null,
        'state' => null,
        'nonce' => null,
        'code_challenge' => null,
        'code_challenge_method' => null,
        'request_uri' => $requestUri,
    ]);

    $this->get('/oauth/authorize?'.http_build_query([
        'client_id' => $this->client->getKey(),
        'request_uri' => $requestUri,
    ]))->assertStatus(400)
        ->assertJsonPath('error', 'invalid_request');
});

test('a non-PAR request_uri is still refused as request_uri_not_supported', function () {
    $this->actingAs(User::factory()->create());

    $response = $this->get(authorizeUrl($this->client, $this->pkce['challenge'], [
        'request_uri' => 'https://client.example.test/request.jwt',
    ]));

    expect(redirectQuery($response->headers->get('Location'))['error'])->toBe('request_uri_not_supported');
});

test('request still takes precedence and stays request_not_supported alongside a PAR uri', function () {
    $requestUri = $this->post('/oauth/par', parPayload())->json('request_uri');

    $this->actingAs(User::factory()->create());

    $response = $this->get(authorizeUrl($this->client, $this->pkce['challenge'], [
        'request' => 'eyJhbGciOiJub25lIn0.e30.',
        'request_uri' => $requestUri,
    ]));

    expect(redirectQuery($response->headers->get('Location'))['error'])->toBe('request_not_supported');
});

test('the PAR endpoint is rate limited like the token endpoint', function () {
    config(['oidc.rate_limits.token_per_minute' => 1]);

    $this->post('/oauth/par', parPayload())->assertCreated();

    $this->post('/oauth/par', parPayload())->assertStatus(429);
});

/**
 * Authorization endpoint URL that carries only `client_id` and a PAR `request_uri`.
 */
function pushedAuthorizeUrl(string $clientId, string $requestUri): string
{
    return '/oauth/authorize?'.http_build_query([
        'client_id' => $clientId,
        'request_uri' => $requestUri,
    ]);
}

/**
 * Follow a pushed authorization request through the consent screen and return the
 * query the client receives on its redirect URI.
 *
 * @return array<string, string>
 */
function approvePushedAuthorization(string $clientId, string $requestUri): array
{
    $authorization = test()->get(pushedAuthorizeUrl($clientId, $requestUri));

    if ($authorization->isRedirect()) {
        return redirectQuery($authorization->headers->get('Location'));
    }

    $authorization->assertOk();

    $approval = test()->post('/oauth/authorize', ['auth_token' => session('authToken')]);

    return redirectQuery($approval->headers->get('Location'));
}

function requirePushedAuthorization(Client $client): Client
{
    $client->forceFill(['is_pushed_authorization_required' => true])->save();

    return $client;
}

test('a client that requires PAR is refused a plain authorization request at its redirect URI', function () {
    config(['oidc.provider_issuer' => 'https://id.example.test']);
    requirePushedAuthorization($this->client);

    $this->actingAs(User::factory()->create());

    $query = redirectQuery($this->get(authorizeUrl($this->client, $this->pkce['challenge']))
        ->assertRedirect()
        ->headers->get('Location'));

    expect($query['error'])->toBe('invalid_request')
        ->and($query['state'])->toBe('state-123')
        ->and($query['iss'])->toBe('https://id.example.test')
        ->and($query)->not->toHaveKey('code');
});

test('a client that requires PAR is refused a plain request without any redirect when the redirect URI is unregistered', function () {
    requirePushedAuthorization($this->client);

    $this->actingAs(User::factory()->create());

    $response = $this->get(authorizeUrl($this->client, $this->pkce['challenge'], [
        'redirect_uri' => 'https://attacker.example.test/callback',
    ]));

    expect($response->getStatusCode())->toBe(401)
        ->and((string) $response->headers->get('Location'))->toBe('');
});

test('a client that requires PAR is refused a plain form POST authorization request', function () {
    requirePushedAuthorization($this->client);

    $this->actingAs(User::factory()->create());

    parse_str((string) parse_url(authorizeUrl($this->client, $this->pkce['challenge']), PHP_URL_QUERY), $parameters);

    $query = redirectQuery($this->post('/oauth/authorize', $parameters)->headers->get('Location'));

    expect($query['error'])->toBe('invalid_request')
        ->and($query)->not->toHaveKey('code');
});

test('a client that requires PAR gets a code through the PAR endpoint', function () {
    requirePushedAuthorization($this->client);
    $requestUri = $this->post('/oauth/par', parPayload())->json('request_uri');

    $this->actingAs(User::factory()->create());

    $query = approvePushedAuthorization((string) $this->client->getKey(), $requestUri);

    expect($query)->toHaveKey('code')
        ->and($query['state'])->toBe('state-123');

    redeemCode($this->client, $query['code'], $this->pkce['verifier'])
        ->assertOk()
        ->assertJsonStructure(['id_token']);
});

test('a client that does not require PAR gets a code both with and without PAR', function () {
    expect($this->client->requiresPushedAuthorizationRequests())->toBeFalse();

    $this->actingAs(User::factory()->create());

    $plainQuery = approveAuthorization($this->client, $this->pkce['challenge']);

    $requestUri = $this->post('/oauth/par', parPayload())->json('request_uri');
    $pushedQuery = approvePushedAuthorization((string) $this->client->getKey(), $requestUri);

    expect($plainQuery)->toHaveKey('code')
        ->and($pushedQuery)->toHaveKey('code');
});

test('a client that requires PAR cannot use a request_uri twice', function () {
    requirePushedAuthorization($this->client);
    $requestUri = $this->post('/oauth/par', parPayload())->json('request_uri');

    $this->actingAs(User::factory()->create());

    expect(approvePushedAuthorization((string) $this->client->getKey(), $requestUri))->toHaveKey('code');

    $this->get(pushedAuthorizeUrl((string) $this->client->getKey(), $requestUri))
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_request');
});

test('a client that requires PAR cannot use an expired request_uri', function () {
    requirePushedAuthorization($this->client);
    $requestUri = $this->post('/oauth/par', parPayload())->json('request_uri');

    $this->travel((int) config('oidc.par_expires_in') + 1)->seconds();
    $this->actingAs(User::factory()->create());

    $this->get(pushedAuthorizeUrl((string) $this->client->getKey(), $requestUri))
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_request');
});

test('a guest who logs in finishes a pushed request without the parameters entering the browser', function () {
    requirePushedAuthorization($this->client);
    User::factory()->create(['email' => 'ada@example.test']);
    $clientId = (string) $this->client->getKey();
    $requestUri = $this->post('/oauth/par', parPayload())->json('request_uri');
    $pushedUrl = url(pushedAuthorizeUrl($clientId, $requestUri));

    $this->get(pushedAuthorizeUrl($clientId, $requestUri))->assertRedirect('/login');

    expect(session('url.intended'))->toBe($pushedUrl)
        ->and(session('url.intended'))->not->toContain('code_challenge');

    // The URI is already spent: a browser without this session cannot redeem it.
    $this->travel((int) config('oidc.par_expires_in') + 1)->seconds();
    $this->post('/login', ['email' => 'ada@example.test', 'password' => 'password'])
        ->assertRedirect($pushedUrl);

    $query = approvePushedAuthorization($clientId, $requestUri);

    expect($query)->toHaveKey('code')
        ->and($query['state'])->toBe('state-123');

    $this->get(pushedAuthorizeUrl($clientId, $requestUri))
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_request');
});

test('a pushed request spent by one browser cannot be redeemed by another', function () {
    requirePushedAuthorization($this->client);
    $clientId = (string) $this->client->getKey();
    $requestUri = $this->post('/oauth/par', parPayload())->json('request_uri');

    $this->get(pushedAuthorizeUrl($clientId, $requestUri))->assertRedirect('/login');

    $this->flushSession();
    $this->actingAs(User::factory()->create());

    $this->get(pushedAuthorizeUrl($clientId, $requestUri))
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_request');
});

test('max_age inside a pushed request forces re-authentication and then finishes the request', function (array $parameters) {
    requirePushedAuthorization($this->client);
    User::factory()->create(['email' => 'ada@example.test']);
    $clientId = (string) $this->client->getKey();

    Date::setTestNow('2026-11-18 10:00:00');
    $this->post('/login', ['email' => 'ada@example.test', 'password' => 'password'])->assertRedirect();

    Date::setTestNow('2026-11-18 10:10:00');
    $requestUri = $this->post('/oauth/par', parPayload($parameters))->json('request_uri');
    $pushedUrl = url(pushedAuthorizeUrl($clientId, $requestUri));

    $this->get(pushedAuthorizeUrl($clientId, $requestUri))->assertRedirect('/login');

    expect(auth()->check())->toBeFalse()
        ->and(session('url.intended'))->toBe($pushedUrl);

    $this->post('/login', ['email' => 'ada@example.test', 'password' => 'password'])
        ->assertRedirect($pushedUrl);

    Date::setTestNow('2026-11-18 10:10:01');
    expect(approvePushedAuthorization($clientId, $requestUri))->toHaveKey('code');
})->with([
    'expired session' => [['max_age' => '60']],
    'forced login' => [['prompt' => 'login', 'max_age' => '0']],
]);

test('a public client that requires PAR is refused a plain request and gets a code through PAR', function () {
    $publicClient = requirePushedAuthorization(createOidcClient(isConfidential: false));
    $clientId = (string) $publicClient->getKey();

    $this->actingAs(User::factory()->create());

    $refused = redirectQuery($this->get(authorizeUrl($publicClient, $this->pkce['challenge']))->headers->get('Location'));

    $requestUri = $this->post('/oauth/par', parPayload([
        'client_id' => $clientId,
        'client_secret' => null,
    ]))->json('request_uri');

    expect($refused['error'])->toBe('invalid_request')
        ->and(approvePushedAuthorization($clientId, $requestUri))->toHaveKey('code');
});

test('discovery keeps require_pushed_authorization_requests false when only some clients require PAR', function () {
    requirePushedAuthorization($this->client);

    $document = $this->getJson('/.well-known/openid-configuration')->json();

    expect($document['require_pushed_authorization_requests'])->toBeFalse()
        ->and($document['pushed_authorization_request_endpoint'])->toEndWith('/oauth/par');
});

/*
 * `/oauth/par` carries no user session: it is registered in the `api` group, so
 * the organisation MFA gate (a `web` middleware keyed on route name) never runs
 * on it, and `oidc.par` is classified ungated in OrganisationRequireMfaTest.
 * Pushing a request must therefore not become a way around that gate: the
 * consent step the `request_uri` feeds is still `passport.authorizations.authorize`.
 */
test('a pushed authorization request does not bypass the organisation MFA gate', function () {
    $owner = User::factory()->create();
    $member = User::factory()->withTwoFactor()->create();
    $organisation = createOrganisationWithOwner($owner, [
        'slug' => 'par-mfa-org',
        'is_mfa_required' => true,
    ]);

    OrganisationMembership::query()->create([
        'organisation_id' => $organisation->getKey(),
        'user_id' => $member->getKey(),
        'roles' => [OrganisationRoleEnum::Member->value],
    ]);

    // The client pushes the request; no user is involved at this point.
    $requestUri = $this->post('/oauth/par', parPayload())
        ->assertCreated()
        ->json('request_uri');

    // A password-only session is exactly what the gate must step up.
    $this->actingAs($member);
    session([
        'oidc.authentication_subject' => (string) $member->getKey(),
        'oidc.authentication_methods' => [AuthenticationMethodEnum::Password->value],
    ]);

    $this->get(pushedAuthorizeUrl((string) $this->client->getKey(), $requestUri))
        ->assertRedirect('/login');

    expect(auth()->check())->toBeFalse()
        // The pushed request is still pending: the gate refused before consent.
        ->and(PushedAuthorizationRequest::query()->where('request_uri', $requestUri)->exists())->toBeTrue();
});
