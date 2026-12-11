<?php

declare(strict_types=1);

use App\Exceptions\InvalidIdTokenHintException;
use App\Models\User;
use App\Oidc\OidcAccessToken;
use App\Services\IdTokenHintValidatorService;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Encoding\ChainedFormatter;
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
    config(['oidc.issuer' => 'https://id.example.test']);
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
 * Re-sign an access token's claims with Passport's key, changing the header `typ` or claims.
 *
 * @param  array<string, mixed>  $claimOverrides
 */
function resignedAccessToken(string $jwt, string $type, array $claimOverrides = []): string
{
    $claims = array_merge(parsedAccessToken($jwt)->claims()->all(), $claimOverrides);
    $configuration = Configuration::forAsymmetricSigner(
        new Sha256,
        InMemory::file(Passport::keyPath('oauth-private.key')),
        InMemory::plainText('empty', 'empty'),
    );

    $builder = $configuration->builder(ChainedFormatter::withUnixTimestampDates())
        ->withHeader('typ', $type)
        ->issuedBy($claims['iss'])
        ->permittedFor(...(array) $claims['aud'])
        ->relatedTo($claims['sub'])
        ->identifiedBy($claims['jti'])
        ->issuedAt($claims['iat'])
        ->canOnlyBeUsedAfter($claims['nbf'])
        ->expiresAt($claims['exp'])
        ->withClaim('client_id', $claims['client_id'])
        ->withClaim('scope', $claims['scope']);

    return $builder->getToken($configuration->signer(), $configuration->signingKey())->toString();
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

test('userinfo accepts a re-signed token that keeps the RFC 9068 shape', function () {
    $accessToken = resignedAccessToken(profileAccessToken($this), OidcAccessToken::TYPE);

    $this->withToken($accessToken)->get('/oauth/userinfo')
        ->assertOk()
        ->assertJsonPath('sub', $this->user->subject);
});

test('userinfo rejects a token with the wrong typ, iss or aud', function (string $type, array $claimOverrides) {
    $accessToken = resignedAccessToken(profileAccessToken($this), $type, $claimOverrides);

    $this->withToken($accessToken)->get('/oauth/userinfo')->assertUnauthorized();
})->with([
    'typ JWT' => ['JWT', []],
    'typ logout+jwt' => ['logout+jwt', []],
    'another issuer' => ['at+jwt', ['iss' => 'https://evil.example.test']],
    'another audience' => ['at+jwt', ['aud' => ['https://api.example.test']]],
]);

test('an access token is refused as id_token_hint', function () {
    expect(fn () => app(IdTokenHintValidatorService::class)->validate(profileAccessToken($this)))
        ->toThrow(InvalidIdTokenHintException::class);
});

test('a hint signed with the id_token key is refused unless typed as an id_token', function (string $type) {
    $hint = mintSignedHint($this->user, $this->client->getKey(), ['typ' => $type]);

    expect(fn () => app(IdTokenHintValidatorService::class)->validate($hint))
        ->toThrow(InvalidIdTokenHintException::class, 'The id_token_hint is not an id_token.');
})->with(['at+jwt', 'logout+jwt']);
