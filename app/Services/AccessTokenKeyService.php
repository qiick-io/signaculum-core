<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SigningAlgorithmEnum;
use JsonException;
use Laravel\Passport\Passport;
use League\OAuth2\Server\CryptKey;
use RuntimeException;
use SensitiveParameter;

/**
 * The Passport key pair that signs RFC 9068 access tokens (RS256), kept apart from the
 * id_token signing keys so an access token can never verify as an id_token hint.
 *
 * The public half is published in the JWKS under its own RFC 7638 `kid`, so resource
 * servers can verify access tokens through discovery (RFC 9068 §4).
 */
final class AccessTokenKeyService
{
    /**
     * Same source as PassportServiceProvider::makeCryptKey('public').
     */
    public function publicKey(): CryptKey
    {
        $configuredKey = str_replace('\\n', "\n", (string) config('passport.public_key'));

        return new CryptKey(
            $configuredKey !== '' ? $configuredKey : 'file://'.Passport::keyPath('oauth-public.key'),
            null,
            Passport::$validateKeyPermissions,
        );
    }

    /**
     * @return array{use: string, alg: string, kid: string, e: string, kty: string, n: string}
     */
    public function publicJwk(): array
    {
        $members = self::rsaMembers(openssl_pkey_get_public($this->publicKey()->getKeyContents()));

        return ['use' => 'sig', 'alg' => SigningAlgorithmEnum::RS256->value, 'kid' => self::thumbprint($members), ...$members];
    }

    /**
     * The `kid` of the pair, computed from the private half when signing.
     */
    public static function kidFor(#[SensitiveParameter] string $privateKeyPem, #[SensitiveParameter] string $passPhrase = ''): string
    {
        return self::thumbprint(self::rsaMembers(openssl_pkey_get_private($privateKeyPem, $passPhrase)));
    }

    /**
     * The public PEM of a private key, to restore a lost `oauth-public.key` without rotating.
     */
    public static function publicPemFor(#[SensitiveParameter] string $privateKeyPem): string
    {
        $key = openssl_pkey_get_private($privateKeyPem);
        $details = $key === false ? false : openssl_pkey_get_details($key);

        if ($details === false) {
            throw new RuntimeException('The Passport private key cannot be read.');
        }

        return $details['key'];
    }

    /**
     * @return array{e: string, kty: string, n: string}
     */
    private static function rsaMembers(mixed $key): array
    {
        $details = $key instanceof \OpenSSLAsymmetricKey ? openssl_pkey_get_details($key) : false;
        $members = $details === false ? null : SigningAlgorithmEnum::RS256->jwkMembers($details);

        if ($members === null) {
            throw new RuntimeException('The Passport access token key is not an RSA key.');
        }

        /** @var array{e: string, kty: string, n: string} $members */
        return $members;
    }

    /**
     * RFC 7638 §3, as for the id_token signing keys.
     *
     * @param  array{e: string, kty: string, n: string}  $members
     *
     * @throws JsonException
     */
    private static function thumbprint(array $members): string
    {
        return SigningAlgorithmEnum::encode(hash('sha256', json_encode($members, JSON_THROW_ON_ERROR), true));
    }
}
