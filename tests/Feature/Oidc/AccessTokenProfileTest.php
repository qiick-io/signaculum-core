<?php

declare(strict_types=1);

use App\Enums\OidcScopeEnum;
use App\Exceptions\InvalidIdTokenHintException;
use App\Models\User;
use App\Oidc\OidcAccessToken;
use App\Services\IdTokenHintValidatorService;
use App\Services\SigningKeyService;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;

/**
 * RFC 9068 JWT access tokens: what Signaculum issues (§2) and what its userinfo resource
 * server accepts (§4), plus explicit typing of id_token_hint (RFC 8725 §3.11).
 */
beforeEach(function () {
    config(['oidc.provider_issuer' => 'https://id.example.test']);
    $this->user = User::factory()->create();
    $this->client = createOidcClient();
    $this->pkce = pkcePair();
});

function profileAccessToken(object $testCase, string $scope = 'openid profile'): string
{
    $testCase->actingAs($testCase->user);
    $code = approveAuthorization($testCase->client, $testCase->pkce['challenge'], ['scope' => $scope, 'nonce' => 'n-1'])['code'];
    $accessToken = redeemCode($testCase->client, $code, $testCase->pkce['verifier'])->json('access_token');
    app('auth')->forgetGuards();

    return $accessToken;
}

function parsedAccessToken(string $jwt): UnencryptedToken
{
    $token = (new Parser(new JoseEncoder))->parse($jwt);
    assert($token instanceof UnencryptedToken);

    return $token;
}

/**
 * Sign raw JWT JSON with RS256, so tests can shape any header or claim (even invalid ones).
 *
 * @param  array<string, mixed>  $header
 * @param  array<string, mixed>  $payload
 */
function signedJwt(array $header, array $payload, ?string $privateKeyPem = null): string
{
    $encode = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    $signingInput = $encode(json_encode(['alg' => 'RS256', ...$header], JSON_UNESCAPED_SLASHES)).'.'.$encode(json_encode($payload, JSON_UNESCAPED_SLASHES));
    openssl_sign($signingInput, $signature, $privateKeyPem ?? file_get_contents(Passport::keyPath('oauth-private.key')), OPENSSL_ALGO_SHA256);

    return $signingInput.'.'.$encode($signature);
}

/**
 * Re-sign an access token with Passport's key, changing the header `typ` or claims
 * (a null override removes the claim).
 *
 * @param  array<string, mixed>  $claimOverrides
 */
function resignedAccessToken(string $jwt, ?string $type, array $claimOverrides = [], ?string $privateKeyPem = null): string
{
    $payload = json_decode(base64_decode(strtr(explode('.', $jwt)[1], '-_', '+/')), true);
    $payload = array_filter(array_merge($payload, $claimOverrides), fn (mixed $value): bool => $value !== null);

    return signedJwt($type === null ? [] : ['typ' => $type], $payload, $privateKeyPem);
}

test('access tokens are RFC 9068 JWTs with the public subject', function () {
    $token = parsedAccessToken(profileAccessToken($this));
    $claims = $token->claims();
    $passportPublicKey = InMemory::file(Passport::keyPath('oauth-public.key'));

    expect((new Validator)->validate($token, new SignedWith(new Sha256, $passportPublicKey)))->toBeTrue()
        ->and($token->headers()->get('typ'))->toBe('at+jwt')
        ->and($claims->get('iss'))->toBe('https://id.example.test')
        ->and($claims->get('aud'))->toBe(['https://id.example.test/oauth/userinfo'])
        ->and($claims->get('sub'))->toBe($this->user->subject)
        ->and($claims->get('client_id'))->toBe($this->client->getKey())
        ->and($claims->get('scope'))->toBe('openid profile')
        ->and($claims->has('iat'))->toBeTrue()
        ->and($claims->has('exp'))->toBeTrue()
        ->and($claims->get('jti'))->toBeString()->not->toBeEmpty();
});

test('client_credentials access tokens use the client id as subject', function () {
    $client = app(ClientRepository::class)->createClientCredentialsGrantClient('Machine');

    $accessToken = $this->post('/oauth/token', [
        'grant_type' => 'client_credentials',
        'client_id' => $client->getKey(),
        'client_secret' => $client->plainSecret,
    ])->assertOk()->json('access_token');

    $claims = parsedAccessToken($accessToken)->claims();

    expect($claims->get('sub'))->toBe($client->getKey())
        ->and($claims->get('client_id'))->toBe($client->getKey());
});

test('the OIDC issuer exposes only its own scopes and refuses the MCP scope', function () {
    expect(array_keys(Passport::$scopes))->toBe(array_keys(OidcScopeEnum::descriptions()));

    $client = app(ClientRepository::class)->createClientCredentialsGrantClient('Machine');

    $this->post('/oauth/token', [
        'grant_type' => 'client_credentials',
        'client_id' => $client->getKey(),
        'client_secret' => $client->plainSecret,
        'scope' => 'mcp:use',
    ])->assertBadRequest()->assertJsonPath('error', 'invalid_scope');
});

test('userinfo accepts a re-signed token that keeps the RFC 9068 shape', function () {
    $accessToken = resignedAccessToken(profileAccessToken($this), OidcAccessToken::TYPE);

    $this->withToken($accessToken)->get('/oauth/userinfo')
        ->assertOk()
        ->assertJsonPath('sub', $this->user->subject);
});

test('userinfo accepts both RFC 9068 media type spellings, case-insensitively', function (string $type) {
    $accessToken = resignedAccessToken(profileAccessToken($this), $type);

    $this->withToken($accessToken)->get('/oauth/userinfo')->assertOk();
})->with(['at+jwt', 'AT+JWT', 'application/at+jwt', 'Application/At+Jwt']);

test('userinfo rejects a token with the wrong typ, iss, aud or claim shapes', function (?string $type, array $claimOverrides) {
    $accessToken = resignedAccessToken(profileAccessToken($this), $type, $claimOverrides);

    $this->withToken($accessToken)->get('/oauth/userinfo')->assertUnauthorized();
})->with([
    'typ JWT' => ['JWT', []],
    'typ logout+jwt' => ['logout+jwt', []],
    'another issuer' => ['at+jwt', ['iss' => 'https://evil.example.test']],
    'another audience' => ['at+jwt', ['aud' => ['https://api.example.test']]],
    'no typ' => [null, []],
    'typ application/jwt' => ['application/jwt', []],
    'no exp' => ['at+jwt', ['exp' => null]],
    'no iat' => ['at+jwt', ['iat' => null]],
    'no sub' => ['at+jwt', ['sub' => null]],
    'another sub' => ['at+jwt', ['sub' => '00000000-0000-4000-8000-000000000000']],
    'another client_id' => ['at+jwt', ['client_id' => '00000000-0000-4000-8000-000000000000']],
    'aud as an object' => ['at+jwt', ['aud' => ['resource' => 'https://id.example.test/oauth/userinfo']]],
    'aud with a non-string' => ['at+jwt', ['aud' => ['https://id.example.test/oauth/userinfo', 7]]],
    'aud as an object with list keys' => ['at+jwt', ['aud' => (object) ['https://id.example.test/oauth/userinfo']]],
    'exp as a numeric string' => ['at+jwt', fn (): array => ['exp' => (string) (time() + 600)]],
    'iat as a numeric string' => ['at+jwt', fn (): array => ['iat' => (string) time()]],
]);

test('introspection refuses a token outside its signed validity window while the row is live', function (array $claimOverrides) {
    $accessToken = resignedAccessToken(profileAccessToken($this), OidcAccessToken::TYPE, $claimOverrides);

    $this->post('/oauth/introspect', [
        'token' => $accessToken,
        'client_id' => $this->client->getKey(),
        'client_secret' => $this->client->plainSecret,
    ])->assertOk()->assertExactJson(['active' => false]);
})->with([
    'signed exp passed' => fn (): array => ['exp' => time() - 60],
    'nbf in the future' => fn (): array => ['nbf' => time() + 600],
    'iat in the future' => fn (): array => ['iat' => time() + 600],
]);

test('userinfo rejects a token whose stored row has expired', function () {
    $accessToken = profileAccessToken($this);
    Passport::token()->newQuery()->update(['expires_at' => now()->subMinute()]);

    $this->withToken($accessToken)->get('/oauth/userinfo')->assertUnauthorized();
});

test('introspection and revocation ignore a token not signed with the Passport key', function () {
    $accessToken = profileAccessToken($this);
    $otherKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($otherKey, $otherKeyPem);
    $forged = resignedAccessToken($accessToken, OidcAccessToken::TYPE, [], $otherKeyPem);
    $credentials = ['client_id' => $this->client->getKey(), 'client_secret' => $this->client->plainSecret];

    $this->post('/oauth/introspect', $credentials + ['token' => $forged])->assertOk()->assertExactJson(['active' => false]);
    $this->post('/oauth/revoke', $credentials + ['token' => $forged])->assertOk();

    expect(Passport::token()->newQuery()->sole()->revoked)->toBeFalse();
    $this->post('/oauth/introspect', $credentials + ['token' => $accessToken])->assertOk()->assertJsonPath('active', true);
});

test('introspection ignores a signed token whose client_id is not the stored owner', function () {
    $accessToken = resignedAccessToken(profileAccessToken($this), OidcAccessToken::TYPE, ['client_id' => createOidcClient()->getKey()]);

    $this->post('/oauth/introspect', [
        'token' => $accessToken,
        'client_id' => $this->client->getKey(),
        'client_secret' => $this->client->plainSecret,
    ])->assertOk()->assertExactJson(['active' => false]);
});

test('a token issued before RFC 9068 is refused, but revoking it still revokes its grant', function () {
    $this->actingAs($this->user);
    $code = approveAuthorization($this->client, $this->pkce['challenge'], ['scope' => 'openid', 'nonce' => 'n-1'])['code'];
    redeemCode($this->client, $code, $this->pkce['verifier'])->assertOk();
    app('auth')->forgetGuards();
    $row = Passport::token()->newQuery()->sole();
    // Passport's previous shape: typ JWT, aud = client id, sub = internal user id, no iss or client_id.
    $legacy = signedJwt(['typ' => 'JWT'], [
        'aud' => $this->client->getKey(),
        'jti' => $row->getKey(),
        'iat' => time(),
        'nbf' => time(),
        'exp' => time() + 600,
        'sub' => (string) $this->user->getKey(),
        'scopes' => ['openid'],
    ]);
    $credentials = ['client_id' => $this->client->getKey(), 'client_secret' => $this->client->plainSecret];

    $this->withToken($legacy)->get('/oauth/userinfo')->assertUnauthorized();
    $this->post('/oauth/introspect', $credentials + ['token' => $legacy])->assertOk()->assertExactJson(['active' => false]);
    $this->post('/oauth/revoke', $credentials + ['token' => $legacy])->assertOk();

    expect($row->refresh()->revoked)->toBeTrue()
        ->and(Passport::refreshToken()->newQuery()->where('access_token_id', $row->getKey())->sole()->revoked)->toBeTrue();
});

test('the legacy revocation fallback accepts only the exact pre RFC 9068 shape', function (array $header, array $claimOverrides) {
    $this->actingAs($this->user);
    $code = approveAuthorization($this->client, $this->pkce['challenge'], ['scope' => 'openid', 'nonce' => 'n-1'])['code'];
    redeemCode($this->client, $code, $this->pkce['verifier'])->assertOk();
    $row = Passport::token()->newQuery()->sole();
    // Datasets cannot see the client id: swap it into the audience shape under test.
    $claimOverrides = match (true) {
        is_array($claimOverrides['aud'] ?? null) => [...$claimOverrides, 'aud' => [$this->client->getKey()]],
        is_object($claimOverrides['aud'] ?? null) => [...$claimOverrides, 'aud' => (object) ['0' => $this->client->getKey()]],
        default => $claimOverrides,
    };
    $legacy = signedJwt($header, [
        'aud' => $this->client->getKey(),
        'jti' => $row->getKey(),
        'iat' => time(),
        'exp' => time() + 600,
        'sub' => (string) $this->user->getKey(),
        ...$claimOverrides,
    ]);

    $this->post('/oauth/revoke', [
        'token' => $legacy,
        'client_id' => $this->client->getKey(),
        'client_secret' => $this->client->plainSecret,
    ])->assertOk();

    expect($row->refresh()->revoked)->toBeFalse();
})->with([
    'no typ' => [[], []],
    'with iss' => [['typ' => 'JWT'], ['iss' => 'https://id.example.test']],
    'aud as a list' => [['typ' => 'JWT'], ['aud' => ['placeholder']]],
    'aud as an object' => [['typ' => 'JWT'], ['aud' => (object) ['0' => 'placeholder']]],
]);

test('a token without granted scopes carries no scope claim', function () {
    $client = app(ClientRepository::class)->createClientCredentialsGrantClient('Machine');

    $accessToken = $this->post('/oauth/token', [
        'grant_type' => 'client_credentials',
        'client_id' => $client->getKey(),
        'client_secret' => $client->plainSecret,
    ])->assertOk()->json('access_token');

    expect(parsedAccessToken($accessToken)->claims()->has('scope'))->toBeFalse();
});

test('issuance refuses a client id that is also a user subject', function (bool $isUserDeleted) {
    $client = app(ClientRepository::class)->createClientCredentialsGrantClient('Machine');
    $user = User::factory()->create(['subject' => $client->getKey()]);

    if ($isUserDeleted) {
        $user->forceFill(['deleted_at' => now()])->saveQuietly();
    }

    $this->withoutExceptionHandling();

    expect(fn () => $this->post('/oauth/token', [
        'grant_type' => 'client_credentials',
        'client_id' => $client->getKey(),
        'client_secret' => $client->plainSecret,
    ]))->toThrow(LogicException::class, 'A client id is also a user subject.');
})->with(['active user' => false, 'soft-deleted user' => true]);

test('an access token is refused as id_token_hint', function () {
    expect(fn () => app(IdTokenHintValidatorService::class)->validate(profileAccessToken($this)))
        ->toThrow(InvalidIdTokenHintException::class);
});

test('a hint signed with the id_token key is refused unless typed as an id_token', function (string $type) {
    $hint = mintSignedHint($this->user, $this->client->getKey(), ['typ' => $type]);

    expect(fn () => app(IdTokenHintValidatorService::class)->validate($hint))
        ->toThrow(InvalidIdTokenHintException::class, 'The id_token_hint is not an id_token.');
})->with(['at+jwt', 'logout+jwt']);

test('a hint with another token profile or without id_token times is refused', function (array $claimOverrides) {
    $signingKey = app(SigningKeyService::class)->activeKey();
    $hint = signedJwt(['kid' => $signingKey->kid, 'typ' => 'JWT'], array_filter([
        'iss' => 'https://id.example.test',
        'sub' => $this->user->subject,
        'aud' => $this->client->getKey(),
        'iat' => time(),
        'exp' => time() + 120,
        ...$claimOverrides,
    ], fn (mixed $value): bool => $value !== null), $signingKey->private_key);

    expect(fn () => app(IdTokenHintValidatorService::class)->validate($hint))
        ->toThrow(InvalidIdTokenHintException::class, 'The id_token_hint is not an id_token.');
})->with([
    'logout events' => [['events' => ['http://schemas.openid.net/event/backchannel-logout' => new stdClass]]],
    'access token client_id' => [['client_id' => '00000000-0000-4000-8000-000000000000']],
    'access token scope' => [['scope' => 'openid']],
    'no iat' => [['iat' => null]],
    'no exp' => [['exp' => null]],
]);
