<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\ClientRegistration;
use App\Models\User;
use App\Policies\DynamicClientRegistrationPolicy;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;

const REGISTRATION_TOKEN = 'fixture-registration-token';

function enableDynamicRegistration(): void
{
    config([
        'oidc.provider_issuer' => 'https://id.example.test',
        'oidc.registration.enabled' => true,
        'oidc.registration.initial_access_token_hash' => hash('sha256', REGISTRATION_TOKEN),
    ]);

    // Register the routes with the operator switch enabled, as bootstrap/app.php does.
    Route::middleware('api')->group(base_path('routes/oidc.php'));
    Route::getRoutes()->refreshNameLookups();
}

test('disabled registration has neither an endpoint nor discovery metadata', function () {
    $this->postJson('/oauth/register')->assertNotFound();
    $this->getJson('/.well-known/openid-configuration')->assertOk()->assertJsonMissingPath('registration_endpoint');
});

test('registration requires both the operator opt-in and a valid initial access token', function () {
    enableDynamicRegistration();

    $this->getJson('/.well-known/openid-configuration')
        ->assertOk()->assertJsonPath('registration_endpoint', 'https://id.example.test/oauth/register');

    $this->postJson('/oauth/register', ['redirect_uris' => [TEST_REDIRECT_URI]])
        ->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
    $this->withToken('wrong-token')->postJson('/oauth/register', ['redirect_uris' => [TEST_REDIRECT_URI]])
        ->assertUnauthorized()->assertJsonPath('error', 'invalid_token');

    expect(Client::query()->count())->toBe(0);
});

test('protected registration creates a public authorization-code client that can sign in', function () {
    enableDynamicRegistration();

    $registered = $this->withToken(REGISTRATION_TOKEN)->postJson('/oauth/register', [
        'client_name' => 'Registered agent',
        'redirect_uris' => [TEST_REDIRECT_URI],
        'token_endpoint_auth_method' => 'none',
        'scope' => 'openid',
        'is_first_party' => true,
    ])->assertCreated()
        ->assertJsonPath('token_endpoint_auth_method', 'none')
        ->assertJsonPath('grant_types', ['authorization_code'])
        ->assertJsonPath('scope', 'openid')
        ->assertJsonMissingPath('client_secret');

    $client = Client::query()->findOrFail($registered->json('client_id'));
    expect($client->is_first_party)->toBeFalse()
        ->and($client->provider)->toBe('users')
        ->and($client->secret)->toBeNull();

    $this->withoutHeader('Authorization')->actingAs(User::factory()->create());
    $pkce = pkcePair();
    $this->get(authorizeUrl($client, $pkce['challenge']))->assertOk()
        ->assertInertia(fn ($page) => $page->where('isDynamicallyRegistered', true)->where('redirectHost', 'client.example.test'));
    $approval = $this->post('/oauth/authorize', ['auth_token' => session('authToken')]);
    $code = redirectQuery($approval->headers->get('Location'))['code'];
    $tokens = redeemCode($client, $code, $pkce['verifier'])->assertOk()
        ->assertJsonStructure(['access_token', 'id_token'])
        ->assertJsonPath('scope', 'openid')
        ->assertJsonMissingPath('refresh_token');
    expect((new Parser(new JoseEncoder))->parse($tokens->json('access_token'))->claims()->get('scope'))
        ->toBe('openid');
});

test('confidential registration returns its secret once and stores a hash', function () {
    enableDynamicRegistration();

    $registered = $this->withToken(REGISTRATION_TOKEN)->postJson('/oauth/register', [
        'redirect_uris' => [TEST_REDIRECT_URI],
        'grant_types' => ['authorization_code', 'refresh_token'],
    ])->assertCreated()
        ->assertHeader('Pragma', 'no-cache')
        ->assertJsonPath('token_endpoint_auth_method', 'client_secret_basic')
        ->assertJsonPath('client_secret_expires_at', 0)
        ->assertJsonPath('grant_types', ['authorization_code', 'refresh_token']);

    $client = Client::query()->findOrFail($registered->json('client_id'));
    expect($registered->headers->get('Cache-Control'))->toContain('no-store')
        ->and($client->plainSecret)->toBeNull()
        ->and(Hash::check($registered->json('client_secret'), $client->secret))->toBeTrue();
});

test('clients remain traceable to the initial access token after rotation', function () {
    enableDynamicRegistration();
    $metadata = ['redirect_uris' => [TEST_REDIRECT_URI]];
    $first = $this->withToken(REGISTRATION_TOKEN)->postJson('/oauth/register', $metadata)->assertCreated();
    $firstTokenId = app(DynamicClientRegistrationPolicy::class)->initialAccessTokenId();

    config(['oidc.registration.initial_access_token_hash' => hash('sha256', 'rotated-fixture-token')]);
    $second = $this->withToken('rotated-fixture-token')->postJson('/oauth/register', $metadata)->assertCreated();

    expect(ClientRegistration::query()->where('initial_access_token_id', $firstTokenId)->sole()->getKey())
        ->toBe($first->json('client_id'))->not->toBe($second->json('client_id'));

    createOidcClient();
    $secondTokenId = app(DynamicClientRegistrationPolicy::class)->initialAccessTokenId();
    $originFilter = ['registration_origin' => $firstTokenId];

    $this->withoutHeader('Authorization')->actingAs(instanceAdmin())
        ->get(route('admin.applications.index', $originFilter))
        ->assertInertia(fn (Assert $page) => $page
            ->has('applications.data', 1)
            ->where('applications.data.0.id', $first->json('client_id'))
            ->where('applications.data.0.registration_origin', $firstTokenId)
            ->where('filters.registration_origin', $firstTokenId)
            ->where('currentRegistrationOrigin', $secondTokenId)
            ->where('registrationOrigins', collect([$firstTokenId, $secondTokenId])->sort()->values()->all()));

    $client = Client::query()->findOrFail($first->json('client_id'));
    $this->delete(route('admin.applications.destroy', $client), [
        'confirmation' => $client->name,
        ...$originFilter,
    ])->assertRedirect(route('admin.applications.index', $originFilter));

    $this->get(route('admin.applications.index', $originFilter))
        ->assertInertia(fn (Assert $page) => $page
            ->has('applications.data', 0)
            ->where('registrationOrigins', [$secondTokenId]));

    expect($client->refresh()->revoked)->toBeTrue()
        ->and(Client::query()->findOrFail($second->json('client_id'))->revoked)->toBeFalse();
});

test('registration refuses unsafe redirect URIs and unsupported client metadata', function (array $metadata, string $error) {
    enableDynamicRegistration();

    $this->withToken(REGISTRATION_TOKEN)->postJson('/oauth/register', [
        'redirect_uris' => [TEST_REDIRECT_URI],
        ...$metadata,
    ])->assertBadRequest()->assertJsonPath('error', $error);

    expect(Client::query()->count())->toBe(0);
})->with([
    'fragment in redirect' => [['redirect_uris' => ['https://client.example.test/callback#fragment']], 'invalid_redirect_uri'],
    'unknown scope' => [['scope' => 'unknown-scope'], 'invalid_client_metadata'],
    'client credentials' => [['grant_types' => ['authorization_code', 'client_credentials']], 'invalid_client_metadata'],
    'software statement' => [['software_statement' => 'statement'], 'invalid_client_metadata'],
    'key URL' => [['jwks_uri' => 'https://client.example.test/keys'], 'invalid_client_metadata'],
    'logo URL' => [['logo_uri' => 'https://client.example.test/logo'], 'invalid_client_metadata'],
    'client URL' => [['client_uri' => 'https://client.example.test/'], 'invalid_client_metadata'],
    'misleading name formatting' => [['client_name' => "Client\u{202E}name"], 'invalid_client_metadata'],
]);

test('registration throttles failed initial access token attempts', function () {
    enableDynamicRegistration();

    for ($attempt = 0; $attempt < DynamicClientRegistrationPolicy::ATTEMPTS_PER_MINUTE; $attempt++) {
        $this->postJson('/oauth/register')->assertUnauthorized();
    }

    $this->withToken(REGISTRATION_TOKEN)->postJson('/oauth/register')->assertStatus(429);
});
