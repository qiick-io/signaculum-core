<?php

declare(strict_types=1);

use App\Models\User;

/**
 * OIDC Core §6.1 / §3.1.2.6: when Request Objects are not supported, advertise
 * that in discovery and reject `request` / `request_uri` with the dedicated
 * error codes instead of issuing a broken success response.
 */
beforeEach(function () {
    $this->client = createOidcClient();
    $this->pkce = pkcePair();
});

test('discovery advertises that request and request_uri are unsupported', function () {
    $document = $this->getJson('/.well-known/openid-configuration')->json();

    expect($document['request_parameter_supported'])->toBeFalse()
        ->and($document['request_uri_parameter_supported'])->toBeFalse();
});

test('an authorization request with request is rejected as request_not_supported', function () {
    $this->actingAs(User::factory()->create());

    $response = $this->get(authorizeUrl($this->client, $this->pkce['challenge'], [
        'request' => 'eyJhbGciOiJub25lIn0.e30.',
    ]));

    $query = redirectQuery($response->headers->get('Location'));

    expect($query['error'])->toBe('request_not_supported')
        ->and($query['state'])->toBe('state-123')
        ->and($query['iss'])->toBe((string) config('oidc.provider_issuer'))
        ->and($query)->not->toHaveKey('code');
});

test('an authorization request with request_uri is rejected as request_uri_not_supported', function () {
    $this->actingAs(User::factory()->create());

    $response = $this->get(authorizeUrl($this->client, $this->pkce['challenge'], [
        'request_uri' => 'https://client.example.test/request.jwt',
    ]));

    $query = redirectQuery($response->headers->get('Location'));

    expect($query['error'])->toBe('request_uri_not_supported')
        ->and($query['state'])->toBe('state-123')
        ->and($query['iss'])->toBe((string) config('oidc.provider_issuer'))
        ->and($query)->not->toHaveKey('code');
});

test('a matched loopback error redirect uses the requested port and returns state and issuer', function (): void {
    $this->client->update(['redirect_uris' => ['http://localhost:3000/cb?mode=native']]);
    $redirectUri = 'http://localhost:49152/cb?mode=native';
    $response = $this->get(authorizeUrl($this->client, $this->pkce['challenge'], [
        'redirect_uri' => $redirectUri,
        'request_uri' => 'https://app.example.test/request',
    ]))->assertRedirect();

    expect(redirectQuery($response->headers->get('Location'), $redirectUri.'&'))->toMatchArray([
        'error' => 'request_uri_not_supported',
        'state' => 'state-123',
        'iss' => (string) config('oidc.provider_issuer'),
    ]);
});

test('request takes precedence over request_uri when both are sent', function () {
    $this->actingAs(User::factory()->create());

    $response = $this->get(authorizeUrl($this->client, $this->pkce['challenge'], [
        'request' => 'eyJhbGciOiJub25lIn0.e30.',
        'request_uri' => 'https://client.example.test/request.jwt',
    ]));

    expect(redirectQuery($response->headers->get('Location'))['error'])->toBe('request_not_supported');
});

test('request with an unregistered redirect_uri is never redirected to', function () {
    $this->actingAs(User::factory()->create());

    $response = $this->get(authorizeUrl($this->client, $this->pkce['challenge'], [
        'request' => 'eyJhbGciOiJub25lIn0.e30.',
        'redirect_uri' => 'https://attacker.example.test/callback',
    ]));

    expect($response->getStatusCode())->toBe(401)
        ->and((string) $response->headers->get('Location'))->not->toContain('attacker');
});

test('a request object with a malformed client id cannot redirect', function () {
    $this->get(authorizeUrl($this->client, $this->pkce['challenge'], [
        'client_id' => 'not-a-uuid',
        'request' => 'request-object',
    ]))->assertUnauthorized()->assertHeaderMissing('Location');
});

test('request with a revoked client is refused with http 401', function () {
    $this->actingAs(User::factory()->create());

    $this->client->forceFill(['revoked' => true])->save();

    $response = $this->get(authorizeUrl($this->client, $this->pkce['challenge'], [
        'request' => 'eyJhbGciOiJub25lIn0.e30.',
    ]));

    expect($response->getStatusCode())->toBe(401)
        ->and((string) $response->headers->get('Location'))->toBe('');
});
