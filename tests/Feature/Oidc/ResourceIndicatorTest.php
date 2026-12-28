<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\ClientRepository;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;

const RESOURCE_API = 'https://resource.example.test/tenant-one';
const OTHER_RESOURCE_API = 'https://resource.example.test/tenant-two';
const DEFAULT_RESOURCE = 'https://id.example.test/oauth/userinfo';

beforeEach(function () {
    config([
        'oidc.provider_issuer' => 'https://id.example.test',
        'oidc.resource_indicators' => [RESOURCE_API, OTHER_RESOURCE_API],
    ]);
    $this->client = createOidcClient();
    allowClientResources($this->client->getKey(), RESOURCE_API, OTHER_RESOURCE_API);
    $this->pkce = pkcePair();
    $this->actingAs(User::factory()->create());
});

function allowClientResources(string $clientId, string ...$resources): void
{
    config(['oidc.client_resource_indicators.'.$clientId => $resources]);
}

function resourceTokenAudience(TestResponse $response): array
{
    return (new Parser(new JoseEncoder))->parse($response->json('access_token'))->claims()->get('aud');
}

test('authorization without a resource still issues userinfo access and refresh tokens', function () {
    $code = approveAuthorization($this->client, $this->pkce['challenge'])['code'];
    $tokens = redeemCode($this->client, $code, $this->pkce['verifier'])->assertOk();

    expect(resourceTokenAudience($tokens))->toBe([DEFAULT_RESOURCE])
        ->and(resourceTokenAudience(refreshTokens($this, $tokens->json('refresh_token'))->assertOk()))
        ->toBe([DEFAULT_RESOURCE]);
});

test('an authorized resource binds access and refresh without being accepted by userinfo', function () {
    $code = approveAuthorization($this->client, $this->pkce['challenge'], ['resource' => RESOURCE_API])['code'];
    $tokens = redeemCode($this->client, $code, $this->pkce['verifier'])->assertOk();

    expect(resourceTokenAudience($tokens))->toBe([RESOURCE_API])
        ->and(verifiedIdToken($tokens->json('id_token'))->claims()->get('aud'))->toBe([(string) $this->client->getKey()]);

    $this->post('/oauth/introspect', [
        'token' => $tokens->json('access_token'),
        'client_id' => $this->client->getKey(),
        'client_secret' => $this->client->plainSecret,
    ])->assertOk()->assertJsonPath('aud', RESOURCE_API);

    app('auth')->forgetGuards();
    $this->withToken($tokens->json('access_token'))->getJson('/oauth/userinfo')->assertUnauthorized();
    $this->withoutHeader('Authorization');

    // The refresh reads the resource from the refresh token's own record. Passport treats a
    // refresh token without its access-token row as revoked, so only the resource row goes.
    $accessTokenId = DB::table('oauth_access_tokens')->where('client_id', $this->client->getKey())->value('id');
    DB::table('oidc_access_token_resources')->where('passport_id', $accessTokenId)->delete();
    $refreshed = refreshTokens($this, $tokens->json('refresh_token'))->assertOk();

    expect(resourceTokenAudience($refreshed))->toBe([RESOURCE_API])
        ->and(resourceTokenAudience(refreshTokens($this, $refreshed->json('refresh_token'))->assertOk()))
        ->toBe([RESOURCE_API]);
});

test('existing userinfo consent does not approve another resource and matching resource consent can be reused', function () {
    $signInCode = approveAuthorization($this->client, $this->pkce['challenge'])['code'];
    redeemCode($this->client, $signInCode, $this->pkce['verifier'])->assertOk();

    $pkce = pkcePair();
    $this->get(authorizeUrl($this->client, $pkce['challenge'], ['resource' => RESOURCE_API]))
        ->assertOk()->assertInertia(fn ($page) => $page->where('resource', RESOURCE_API));
    $approval = $this->post('/oauth/authorize', ['auth_token' => session('authToken')]);
    $code = redirectQuery($approval->headers->get('Location'))['code'];
    redeemCode($this->client, $code, $pkce['verifier'])->assertOk();

    $this->get(authorizeUrl($this->client, pkcePair()['challenge'], ['resource' => RESOURCE_API]))
        ->assertRedirect();
    $silent = $this->get(authorizeUrl($this->client, pkcePair()['challenge'], [
        'resource' => OTHER_RESOURCE_API,
        'prompt' => 'none',
    ]))->assertRedirect();

    expect(redirectQuery($silent->headers->get('Location'))['error'])->toBe('consent_required');
});

test('first-party clients require consent for external resources', function () {
    $this->client->forceFill(['is_first_party' => true])->save();

    $this->get(authorizeUrl($this->client, $this->pkce['challenge'], ['resource' => RESOURCE_API]))
        ->assertOk()->assertInertia(fn ($page) => $page->where('resource', RESOURCE_API));
});

test('removing a client resource permission deactivates introspection and prevents refresh', function () {
    $code = approveAuthorization($this->client, $this->pkce['challenge'], ['resource' => RESOURCE_API])['code'];
    $tokens = redeemCode($this->client, $code, $this->pkce['verifier'])->assertOk();
    allowClientResources($this->client->getKey(), OTHER_RESOURCE_API);

    $this->post('/oauth/introspect', [
        'token' => $tokens->json('access_token'),
        'client_id' => $this->client->getKey(),
        'client_secret' => $this->client->plainSecret,
    ])->assertOk()->assertExactJson(['active' => false]);
    refreshTokens($this, $tokens->json('refresh_token'))->assertBadRequest()->assertJsonPath('error', 'invalid_target');
});

test('the token endpoint refuses an audience outside the authorization code or refresh grant', function () {
    $code = approveAuthorization($this->client, $this->pkce['challenge'], ['resource' => RESOURCE_API])['code'];
    $exchange = [
        'grant_type' => 'authorization_code',
        'client_id' => $this->client->getKey(),
        'client_secret' => $this->client->plainSecret,
        'redirect_uri' => TEST_REDIRECT_URI,
        'code' => $code,
        'code_verifier' => $this->pkce['verifier'],
    ];

    $this->post('/oauth/token', [...$exchange, 'resource' => DEFAULT_RESOURCE])
        ->assertBadRequest()->assertJsonPath('error', 'invalid_target');
    $tokens = $this->post('/oauth/token', [...$exchange, 'resource' => RESOURCE_API])->assertOk();

    $this->post('/oauth/token', [
        'grant_type' => 'refresh_token',
        'client_id' => $this->client->getKey(),
        'client_secret' => $this->client->plainSecret,
        'refresh_token' => $tokens->json('refresh_token'),
        'resource' => OTHER_RESOURCE_API,
    ])->assertBadRequest()->assertJsonPath('error', 'invalid_target');

    expect(resourceTokenAudience(refreshTokens($this, $tokens->json('refresh_token'))->assertOk()))->toBe([RESOURCE_API]);
});

test('authorize rejects unknown, malformed or repeated resource indicators with state', function (string $encodedIndicator) {
    $authorization = $this->get(authorizeUrl($this->client, $this->pkce['challenge']).'&'.$encodedIndicator);

    $parameters = redirectQuery($authorization->headers->get('Location'));
    expect($parameters)->toMatchArray([
        'error' => 'invalid_target',
        'state' => 'state-123',
        'iss' => 'https://id.example.test',
    ]);
})->with([
    'unknown' => 'resource=https%3A%2F%2Fresource.example.test%2Funregistered',
    'fragment' => 'resource=https%3A%2F%2Fresource.example.test%2Ftenant-one%23fragment',
    'array' => 'resource%5B%5D='.rawurlencode(RESOURCE_API),
    'nonliteral field name' => '%20resource='.rawurlencode(RESOURCE_API),
    'repeated' => 'resource='.rawurlencode(RESOURCE_API).'&resource='.rawurlencode(OTHER_RESOURCE_API),
]);

test('PAR binds the pushed resource even if the front channel supplies another target', function () {
    $pushed = $this->post('/oauth/par', [
        'client_id' => $this->client->getKey(),
        'client_secret' => $this->client->plainSecret,
        'response_type' => 'code',
        'redirect_uri' => TEST_REDIRECT_URI,
        'scope' => 'openid',
        'nonce' => 'resource-nonce',
        'code_challenge' => $this->pkce['challenge'],
        'code_challenge_method' => 'S256',
        'resource' => RESOURCE_API,
    ])->assertCreated();

    $this->get('/oauth/authorize?'.http_build_query([
        'client_id' => $this->client->getKey(),
        'request_uri' => $pushed->json('request_uri'),
        'resource' => OTHER_RESOURCE_API,
    ]))->assertOk();

    $approval = $this->post('/oauth/authorize', ['auth_token' => session('authToken')]);
    $code = redirectQuery($approval->headers->get('Location'))['code'];

    expect(resourceTokenAudience(redeemCode($this->client, $code, $this->pkce['verifier'])->assertOk()))->toBe([RESOURCE_API]);
});

test('an unrelated silent authorization cannot overwrite an open consent resource', function () {
    $this->get(authorizeUrl($this->client, $this->pkce['challenge'], ['resource' => RESOURCE_API]))->assertOk();
    $consentToken = session('authToken');

    $this->get(authorizeUrl($this->client, pkcePair()['challenge'], [
        'resource' => OTHER_RESOURCE_API,
        'prompt' => 'none',
    ]))->assertRedirect();

    $approval = $this->post('/oauth/authorize', ['auth_token' => $consentToken]);
    $code = redirectQuery($approval->headers->get('Location'))['code'];

    expect(resourceTokenAudience(redeemCode($this->client, $code, $this->pkce['verifier'])->assertOk()))->toBe([RESOURCE_API]);
});

test('device-code exchange accepts an approved resource and binds subsequent refreshes', function () {
    $this->client = deviceAuthorizationClient();
    allowClientResources($this->client->getKey(), RESOURCE_API, OTHER_RESOURCE_API);
    $device = $this->postJson(route('passport.device.code'), [
        'client_id' => $this->client->getKey(),
        'scope' => 'openid',
        'resource' => RESOURCE_API,
    ])->assertOk();

    $this->get(route('passport.device.authorizations.authorize', ['user_code' => $device->json('user_code')]))
        ->assertOk()->assertInertia(fn ($page) => $page->where('resource', RESOURCE_API));
    $this->post(route('passport.device.authorizations.approve'), ['auth_token' => session('authToken')])->assertRedirect();

    $exchange = [
        'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
        'client_id' => $this->client->getKey(),
        'device_code' => $device->json('device_code'),
    ];
    $this->post('/oauth/token', [...$exchange, 'resource' => OTHER_RESOURCE_API])
        ->assertBadRequest()->assertJsonPath('error', 'invalid_target');
    $response = $this->post('/oauth/token', $exchange)->assertOk();

    expect(resourceTokenAudience($response))->toBe([RESOURCE_API])
        ->and(resourceTokenAudience(refreshTokens($this, $response->json('refresh_token'))->assertOk()))
        ->toBe([RESOURCE_API]);
});

test('a device code approved for userinfo cannot select an external resource at exchange', function () {
    $this->client = deviceAuthorizationClient();
    allowClientResources($this->client->getKey(), RESOURCE_API);
    $device = issueDeviceCode($this->client);
    approveDeviceAuthorization($device['user_code']);

    $this->post('/oauth/token', [
        'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
        'client_id' => $this->client->getKey(),
        'device_code' => $device['device_code'],
        'resource' => RESOURCE_API,
    ])->assertBadRequest()->assertJsonPath('error', 'invalid_target');

    expect(resourceTokenAudience(redeemDeviceCode($this->client, $device['device_code'])->assertOk()))->toBe([DEFAULT_RESOURCE]);
});

test('client credentials can select an approved resource and reject an unapproved target', function () {
    $client = app(ClientRepository::class)->createClientCredentialsGrantClient('Resource client');
    allowClientResources($client->getKey(), RESOURCE_API);
    $request = [
        'grant_type' => 'client_credentials',
        'client_id' => $client->getKey(),
        'client_secret' => $client->plainSecret,
    ];

    $this->post('/oauth/token', [...$request, 'resource' => OTHER_RESOURCE_API])
        ->assertBadRequest()->assertJsonPath('error', 'invalid_target');
    $this->call('POST', '/oauth/token', [...$request, 'resource' => RESOURCE_API], server: [
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
    ], content: http_build_query([...$request, 'resource' => OTHER_RESOURCE_API]).'&resource='.rawurlencode(RESOURCE_API))
        ->assertBadRequest()->assertJsonPath('error', 'invalid_target');
    expect(resourceTokenAudience($this->post('/oauth/token', [...$request, 'resource' => RESOURCE_API])->assertOk()))
        ->toBe([RESOURCE_API]);
});
