<?php

declare(strict_types=1);

use App\Actions\RotateSigningKeyAction;
use App\Models\SigningKey;
use App\Models\User;
use App\Services\AccessTokenKeyService;
use App\Services\SigningKeyService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Passport\Passport;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;

test('the jwks publishes the active RS256 key without private material', function () {
    $response = $this->get('/.well-known/jwks.json')->assertOk();

    $keys = $response->json('keys');
    $activeKey = SigningKey::query()->active()->sole();

    expect($keys)->toHaveCount(2)
        ->and($keys[0])->toMatchArray(['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => $activeKey->kid])
        ->and($keys[0])->toHaveKeys(['n', 'e'])
        ->and($keys[0])->not->toHaveKeys(['d', 'p', 'q', 'dp', 'dq', 'qi']);

    expect($response->headers->get('Content-Type'))->toBe('application/jwk-set+json');
});

test('the jwk modulus and exponent match the stored public key', function () {
    $jwk = $this->get('/.well-known/jwks.json')->json('keys.0');
    $keyDetails = openssl_pkey_get_details(openssl_pkey_get_public(SigningKey::query()->sole()->public_key));

    $base64Url = fn (string $binary): string => rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');

    expect($jwk['n'])->toBe($base64Url($keyDetails['rsa']['n']))
        ->and($jwk['e'])->toBe($base64Url($keyDetails['rsa']['e']));
});

test('the kid is the RFC 7638 thumbprint of the key', function () {
    $jwk = $this->get('/.well-known/jwks.json')->json('keys.0');

    $canonicalJwk = sprintf('{"e":"%s","kty":"RSA","n":"%s"}', $jwk['e'], $jwk['n']);
    $thumbprint = rtrim(strtr(base64_encode(hash('sha256', $canonicalJwk, true)), '+/', '-_'), '=');

    expect($jwk['kid'])->toBe($thumbprint);
});

test('the private key is encrypted at rest', function () {
    $this->get('/.well-known/jwks.json');

    $storedPrivateKey = DB::table('signing_keys')->value('private_key');

    expect($storedPrivateKey)->not->toContain('PRIVATE KEY');
});

test('a rotated key stays published during the overlap and then disappears', function () {
    config(['oidc.signing_key_overlap_hours' => 24]);

    $oldKey = app(RotateSigningKeyAction::class)->execute();
    $newKey = app(RotateSigningKeyAction::class)->execute();

    expect($oldKey->refresh()->retired_at)->toBeNull()
        ->and(SigningKey::query()->active()->sole()->is($oldKey))->toBeTrue();

    $publishedKids = fn (): array => collect($this->get('/.well-known/jwks.json')->json('keys'))->pluck('kid')->slice(0, -1)->values()->all();

    expect($publishedKids())->toBe([$newKey->kid, $oldKey->kid]);

    $this->travel(SigningKeyService::DISCOVERY_CACHE_SECONDS)->seconds();
    expect(app(SigningKeyService::class)->activeKey()->is($newKey))->toBeTrue()
        ->and($oldKey->refresh()->retired_at)->not->toBeNull()
        ->and($oldKey->private_key)->toBeNull()
        ->and($publishedKids())->toBe([$newKey->kid, $oldKey->kid]);

    Date::setTestNow(Date::now()->addHours(25));

    expect($publishedKids())->toBe([$newKey->kid]);
});

test('JWKS publishes ES256 components and isolates unsupported algorithms and mismatched keys', function () {
    $original = app(SigningKeyService::class)->activeKey();
    config(['oidc.signing_algorithm' => 'ES256']);
    $staged = app(RotateSigningKeyAction::class)->execute();

    foreach (['PS256', 'ES256'] as $algorithm) {
        SigningKey::query()->create([
            'kid' => 'unknown-or-mismatched-'.$algorithm,
            'algorithm' => $algorithm,
            'public_key' => $original->public_key,
        ]);
    }

    $response = $this->get('/.well-known/jwks.json')->assertOk()->assertJsonCount(3, 'keys')
        ->assertJsonPath('keys.0.kid', $staged->kid)
        ->assertJsonPath('keys.0.alg', 'ES256')
        ->assertJsonPath('keys.0.kty', 'EC')
        ->assertJsonPath('keys.0.crv', 'P-256');

    expect($response->json('keys.0.x'))->toHaveLength(43)
        ->and($response->json('keys.0.y'))->toHaveLength(43);

    $this->get('/.well-known/openid-configuration')
        ->assertJsonPath('id_token_signing_alg_values_supported', ['RS256', 'ES256']);
});

test('the database refuses a second active signing key', function () {
    $key = app(SigningKeyService::class)->activeKey();

    expect(fn () => SigningKey::query()->create([
        'kid' => 'second-active-key',
        'algorithm' => $key->algorithm,
        'public_key' => $key->public_key,
        'is_active' => true,
    ]))->toThrow(UniqueConstraintViolationException::class);
});

test('rotation reuses the staged successor and keeps signing with the active key until promotion', function (): void {
    $keys = app(SigningKeyService::class);
    $rotation = app(RotateSigningKeyAction::class);
    $active = $keys->activeKey();
    $staged = $rotation->execute();

    expect($rotation->execute()->is($staged))->toBeTrue()
        ->and($rotation->execute(shouldStage: false)->is($active))->toBeTrue()
        ->and(SigningKey::query()->count())->toBe(2);
});

test('an unsupported rotation algorithm leaves the existing JWKS and signer intact', function (): void {
    $active = app(SigningKeyService::class)->activeKey();
    config(['oidc.signing_algorithm' => 'unsupported']);

    expect(fn () => app(RotateSigningKeyAction::class)->execute())
        ->toThrow(RuntimeException::class, 'Unsupported OIDC signing algorithm.')
        ->and(SigningKey::query()->sole()->is($active))->toBeTrue();

    $this->get('/.well-known/jwks.json')->assertOk()->assertJsonCount(2, 'keys')->assertJsonPath('keys.0.kid', $active->kid);
});

test('signing rejects invalid storage without retiring the current key', function (array $invalidFields, string $message): void {
    $keys = app(SigningKeyService::class);
    $active = $keys->activeKey();
    $staged = app(RotateSigningKeyAction::class)->execute();
    $staged->forceFill($invalidFields)->save();
    $this->travel(SigningKeyService::DISCOVERY_CACHE_SECONDS)->seconds();

    expect($keys->activeKey()->is($active))->toBeTrue()
        ->and(fn () => app(RotateSigningKeyAction::class)->execute())->toThrow(RuntimeException::class, $message)
        ->and(SigningKey::query()->active()->sole()->is($active))->toBeTrue()
        ->and($active->refresh()->private_key)->not->toBeNull()
        ->and($active->retired_at)->toBeNull();
})->with([
    'unknown schema' => [['schema_version' => 999], 'The active signing key has an unsupported format.'],
    'missing private key' => [['private_key' => null], 'The active signing key is missing key material.'],
]);

test('signing key IDs are case exact in storage', function () {
    $key = app(SigningKeyService::class)->activeKey();

    foreach (['Key-case', 'key-case'] as $kid) {
        SigningKey::query()->create(['kid' => $kid, 'algorithm' => $key->algorithm, 'public_key' => $key->public_key]);
    }

    expect(SigningKey::query()->where('kid', 'Key-case')->sole()->kid)->toBe('Key-case')
        ->and(SigningKey::query()->where('kid', 'key-case')->sole()->kid)->toBe('key-case');
});

test('the rotate command creates a new active key', function () {
    $this->artisan('signaculum:rotate-signing-key')->assertSuccessful();
    $this->artisan('signaculum:rotate-signing-key')->assertSuccessful();

    expect(SigningKey::query()->count())->toBe(2)
        ->and(SigningKey::query()->active()->count())->toBe(1);
});

test('the jwks publishes the access token key last, under the kid access tokens carry', function () {
    $user = User::factory()->create();
    $client = createOidcClient();
    $pkce = pkcePair();
    $this->actingAs($user);
    $code = approveAuthorization($client, $pkce['challenge'], ['scope' => 'openid', 'nonce' => 'n'])['code'];
    $accessToken = redeemCode($client, $code, $pkce['verifier'])->json('access_token');

    $kid = (new Parser(new JoseEncoder))->parse($accessToken)->headers()->get('kid');
    $jwk = collect($this->get('/.well-known/jwks.json')->json('keys'))->last();
    $passportKey = openssl_pkey_get_details(openssl_pkey_get_public(file_get_contents(Passport::keyPath('oauth-public.key'))));
    $base64Url = fn (string $binary): string => rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');

    expect($jwk)->toMatchArray(['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => $kid])
        ->and($jwk['n'])->toBe($base64Url($passportKey['rsa']['n']))
        ->and($kid)->not->toBe(SigningKey::query()->active()->sole()->kid);
});

test('the jwks keeps serving the id_token keys when the access token key is broken', function () {
    Exceptions::fake();
    config(['passport.public_key' => 'not a key']);

    $this->get('/.well-known/jwks.json')
        ->assertOk()
        ->assertJsonCount(1, 'keys')
        ->assertJsonPath('keys.0.kid', SigningKey::query()->active()->sole()->kid);

    Exceptions::assertReported(LogicException::class);
});

test('the access token key thumbprint hides key material from stack traces', function () {
    $parameters = (new ReflectionMethod(AccessTokenKeyService::class, 'kidFor'))->getParameters();

    expect(array_map(fn (ReflectionParameter $parameter): int => count($parameter->getAttributes(SensitiveParameter::class)), $parameters))
        ->toBe([1, 1]);
});
