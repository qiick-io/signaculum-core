<?php

declare(strict_types=1);

use App\Models\User;
use App\Oidc\OidcAuthCodeGrant;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    $this->client = createOidcClient();
    $this->pkce = pkcePair();
});

test('a guest is sent to the login page first', function () {
    $this->get(authorizeUrl($this->client, $this->pkce['challenge']))
        ->assertRedirect('/login');
});

test('a signed-in user sees the consent screen', function () {
    $this->actingAs(User::factory()->create());

    $this->get(authorizeUrl($this->client, $this->pkce['challenge']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('oauth/authorize')
            ->where('clientName', 'Example app')
            ->has('scopes', 3)
            ->has('authToken'));
});

test('approving redirects back with a code and the original state', function () {
    $this->actingAs(User::factory()->create());

    $query = approveAuthorization($this->client, $this->pkce['challenge']);

    expect($query)->toHaveKey('code')
        ->and($query['state'])->toBe('state-123');
});

test('authorize returns the code to the requested HTTP loopback port', function (string $registeredUri, string $redirectUri): void {
    $this->client->update(['redirect_uris' => [$registeredUri]]);
    $this->actingAs(User::factory()->create());

    $this->get(authorizeUrl($this->client, $this->pkce['challenge'], ['redirect_uri' => $redirectUri]))
        ->assertOk();

    $approval = $this->post('/oauth/authorize', ['auth_token' => session('authToken')])->assertRedirect();
    $expectedPrefix = $redirectUri.(str_contains($redirectUri, '?') ? '&' : '?');

    expect(redirectQuery($approval->headers->get('Location'), $expectedPrefix))->toHaveKey('code');
})->with([
    'localhost without a registered port' => ['http://localhost/cb?mode=native', 'http://localhost:49152/cb?mode=native'],
    'IPv4 with a registered port' => ['http://127.0.0.1:3000/cb', 'http://127.0.0.1:49152/cb'],
    'IPv6 with a registered port' => ['http://[::1]:3000/cb', 'http://[::1]:49152/cb'],
]);

test('denying redirects back with access_denied and the state', function () {
    $this->actingAs(User::factory()->create());

    $this->get(authorizeUrl($this->client, $this->pkce['challenge']))->assertOk();
    $authToken = session('authToken');

    $query = redirectQuery($this->delete('/oauth/authorize', ['auth_token' => $authToken])->headers->get('Location'));

    expect($query['error'])->toBe('access_denied')
        ->and($query['state'])->toBe('state-123');
    expect(Cache::store('database')->lock('oidc:consent:'.hash('sha256', $authToken), 60)->get())->toBeFalse();
});

test('a consent decision is refused when another request has claimed the form', function (string $method) {
    $this->actingAs(User::factory()->create());
    $this->get(authorizeUrl($this->client, $this->pkce['challenge']))->assertOk();
    $authToken = session('authToken');

    $claim = Cache::store('database')->lock('oidc:consent:'.hash('sha256', $authToken), 60);
    expect($claim->get())->toBeTrue();

    $this->call($method, '/oauth/authorize', ['auth_token' => $authToken])->assertForbidden();
    $this->assertDatabaseCount('oauth_auth_codes', 0);
})->with(['POST', 'DELETE']);

test('an expired consent form is refused even when the session still holds it', function () {
    config(['session.lifetime' => 1]);
    $this->actingAs(User::factory()->create());
    $this->get(authorizeUrl($this->client, $this->pkce['challenge']))->assertOk();
    $authToken = session('authToken');

    $this->travel(1)->minute();

    $this->post('/oauth/authorize', ['auth_token' => $authToken])->assertForbidden();
    $this->assertDatabaseCount('oauth_auth_codes', 0);
});

test('PKCE is required, also for confidential clients', function () {
    $this->actingAs(User::factory()->create());

    $response = $this->get(authorizeUrl($this->client, $this->pkce['challenge'], [
        'code_challenge' => null,
        'code_challenge_method' => null,
    ]));

    $query = redirectQuery($response->headers->get('Location'));

    expect($query['error'])->toBe('invalid_request')
        ->and($query['state'])->toBe('state-123')
        ->and($query)->not->toHaveKey('code');
});

test('the plain code challenge method is refused', function () {
    $this->actingAs(User::factory()->create());

    $response = $this->get(authorizeUrl($this->client, $this->pkce['verifier'], ['code_challenge_method' => 'plain']));

    expect(redirectQuery($response->headers->get('Location'))['error'])->toBe('invalid_request');
});

test('a nonce is required for openid requests', function () {
    $this->actingAs(User::factory()->create());

    $response = $this->get(authorizeUrl($this->client, $this->pkce['challenge'], ['nonce' => null]));

    expect(redirectQuery($response->headers->get('Location'))['error'])->toBe('invalid_request');
});

test('authorize refuses a 300 byte nonce before asking for consent', function () {
    $this->actingAs(User::factory()->create());

    $response = $this->get(authorizeUrl($this->client, $this->pkce['challenge'], ['nonce' => str_repeat('n', 300)]));
    $response->assertRedirect();

    expect(redirectQuery($response->headers->get('Location')))->toMatchArray([
        'error' => 'invalid_request',
        'state' => 'state-123',
    ])->not->toHaveKey('code');
});

test('retired configuration cannot relax nonce or PKCE validation', function (array $parameters) {
    config(['oidc.require_pkce' => false, 'oidc.require_nonce' => false]);
    $this->actingAs(User::factory()->create());

    $response = $this->get(authorizeUrl($this->client, $this->pkce['challenge'], $parameters))->assertRedirect();

    expect(redirectQuery($response->headers->get('Location')))->toMatchArray([
        'error' => 'invalid_request',
        'state' => 'state-123',
    ])->not->toHaveKey('code');
})->with([
    'missing PKCE' => [['code_challenge' => null, 'code_challenge_method' => null]],
    'missing nonce' => [['nonce' => null]],
]);

test('the isolated conformance server can test the basic code flow without PKCE or nonce', function () {
    app()->instance(OidcAuthCodeGrant::CONFORMANCE_BINDING, true);
    $this->actingAs(User::factory()->create());

    $this->get(authorizeUrl($this->client, $this->pkce['challenge'], [
        'code_challenge' => null,
        'code_challenge_method' => null,
        'nonce' => null,
    ]))->assertOk()->assertInertia(fn ($page) => $page->component('oauth/authorize'));

    $response = $this->get(authorizeUrl($this->client, $this->pkce['verifier'], ['code_challenge_method' => 'plain']));

    expect(redirectQuery($response->headers->get('Location'))['error'])->toBe('invalid_request');
});

test('public clients still require PKCE and nonce on the isolated conformance server', function () {
    app()->instance(OidcAuthCodeGrant::CONFORMANCE_BINDING, true);
    $client = createOidcClient(isConfidential: false);
    $this->actingAs(User::factory()->create());

    $this->getJson(authorizeUrl($client, $this->pkce['challenge'], [
        'code_challenge' => null,
        'code_challenge_method' => null,
    ]))->assertBadRequest()->assertJsonPath('error', 'invalid_request');

    $response = $this->get(authorizeUrl($client, $this->pkce['challenge'], ['nonce' => null]))->assertRedirect();

    expect(redirectQuery($response->headers->get('Location')))->toMatchArray([
        'error' => 'invalid_request',
        'state' => 'state-123',
    ])->not->toHaveKey('code');
});

test('an unregistered redirect uri is never redirected to', function () {
    $this->actingAs(User::factory()->create());

    $response = $this->get(authorizeUrl($this->client, $this->pkce['challenge'], [
        'redirect_uri' => 'https://attacker.example.test/callback',
    ]));

    expect($response->getStatusCode())->toBe(401)
        ->and((string) $response->headers->get('Location'))->not->toContain('attacker');
});

test('a redirect uri that only shares a prefix with a registered one is refused', function () {
    $this->actingAs(User::factory()->create());

    $response = $this->get(authorizeUrl($this->client, $this->pkce['challenge'], [
        'redirect_uri' => TEST_REDIRECT_URI.'/extra',
    ]));

    expect($response->getStatusCode())->toBe(401);
});

test('an unknown or malformed client id is refused', function (string $clientId) {
    $this->actingAs(User::factory()->create());

    $this->get(authorizeUrl($this->client, $this->pkce['challenge'], ['client_id' => $clientId]))
        ->assertStatus(401);
})->with([
    'unknown UUID' => '00000000-0000-0000-0000-000000000000',
    'non-UUID' => 'not-a-uuid',
]);

test('prompt=none without a session returns login_required to the client', function () {
    $response = $this->get(authorizeUrl($this->client, $this->pkce['challenge'], ['prompt' => 'none']));

    $query = redirectQuery($response->headers->get('Location'));

    expect($query['error'])->toBe('login_required')
        ->and($query['state'])->toBe('state-123');
});

test('response types other than code are refused', function () {
    $this->actingAs(User::factory()->create());

    $response = $this->get(authorizeUrl($this->client, $this->pkce['challenge'], ['response_type' => 'token']));

    expect($response->getStatusCode())->toBeGreaterThanOrEqual(300)
        ->and((string) $response->headers->get('Location'))->not->toContain('access_token');
});
