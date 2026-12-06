<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\RotateSigningKeyAction;
use App\Data\SigningKeyMaterialData;
use App\Enums\SigningAlgorithmEnum;
use App\Models\SigningKey;
use Illuminate\Support\Facades\Date;
use JsonException;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use RuntimeException;
use Throwable;

/**
 * Uses the stored algorithm for each signing key. Retired public keys support
 * logout hints independently of the shorter JWKS publication window.
 */
final class SigningKeyService
{
    public const int JWKS_CACHE_SECONDS = 300;

    public const int DISCOVERY_CACHE_SECONDS = 3600;

    public function activeKey(): SigningKey
    {
        $activeKey = SigningKey::query()->active()->first();

        if ($activeKey !== null && ! SigningKey::query()->staged()->where('activated_at', '<=', Date::now('UTC'))->exists()) {
            return $activeKey;
        }

        return app(RotateSigningKeyAction::class)->execute(shouldStage: false);
    }

    /** @return array{keys: list<array<string, string>>} */
    public function publicKeySet(): array
    {
        if (! SigningKey::query()->active()->exists()) {
            $this->activeKey();
        }

        $retiredAfter = Date::now('UTC')->subHours((int) config('oidc.signing_key_overlap_hours'));
        $keys = [];

        foreach (SigningKey::query()->published($retiredAfter)->latest('id')->get() as $key) {
            $algorithm = SigningAlgorithmEnum::tryFrom($key->algorithm);
            $members = $algorithm === null ? null : $this->jwkMembers($algorithm, $key->public_key);

            if ($members !== null) {
                $keys[] = ['use' => 'sig', 'alg' => $key->algorithm, 'kid' => $key->kid, ...$members];
            }
        }

        return ['keys' => $keys];
    }

    public function signingConfiguration(SigningKey $key): Configuration
    {
        $algorithm = SigningAlgorithmEnum::tryFrom($key->algorithm);
        $publicKey = $key->public_key;

        if ($algorithm === null || $this->jwkMembers($algorithm, $publicKey) === null
            || $key->schema_version !== SigningKey::SCHEMA_VERSION) {
            throw new RuntimeException('The active signing key has an unsupported format.');
        }

        $privateKey = $key->private_key;

        if ($privateKey === null || $privateKey === '' || $publicKey === '') {
            throw new RuntimeException('The active signing key is missing key material.');
        }

        return Configuration::forAsymmetricSigner(
            $algorithm->signer(),
            InMemory::plainText($privateKey),
            InMemory::plainText($publicKey),
        );
    }

    public function hasValidSignature(SigningKey $key, UnencryptedToken $token): bool
    {
        $algorithm = SigningAlgorithmEnum::tryFrom($key->algorithm);
        $publicKey = $key->public_key;

        if ($algorithm === null || $publicKey === '' || $this->jwkMembers($algorithm, $publicKey) === null) {
            return false;
        }

        try {
            (new SignedWith($algorithm->signer(), InMemory::plainText($publicKey)))->assert($token);

            return true;
        } catch (Throwable) {
            // Invalid JWT signatures and unreadable key material both fail closed.
            return false;
        }
    }

    /**
     * RFC 7638 §3: hash the required JWK members in lexicographic order.
     *
     * @throws JsonException
     */
    public function generateKeyMaterial(): SigningKeyMaterialData
    {
        $algorithm = SigningAlgorithmEnum::tryFrom((string) config('oidc.signing_algorithm'))
            ?? throw new RuntimeException('Unsupported OIDC signing algorithm.');
        $privateKey = openssl_pkey_new($algorithm->opensslOptions());

        if ($privateKey === false || ! openssl_pkey_export($privateKey, $privateKeyPem)) {
            throw new RuntimeException('OpenSSL could not generate an OIDC signing key.');
        }

        $keyDetails = openssl_pkey_get_details($privateKey);
        $jwk = $keyDetails === false ? null : $algorithm->jwkMembers($keyDetails);

        if ($keyDetails === false || $jwk === null) {
            throw new RuntimeException('OpenSSL could not read the generated signing key.');
        }

        return new SigningKeyMaterialData(
            kid: SigningAlgorithmEnum::encode(hash('sha256', json_encode($jwk, JSON_THROW_ON_ERROR), true)),
            algorithm: $algorithm->value,
            publicKeyPem: $keyDetails['key'],
            privateKeyPem: $privateKeyPem,
        );
    }

    /** @return array<string, string>|null */
    private function jwkMembers(SigningAlgorithmEnum $algorithm, string $publicKeyPem): ?array
    {
        $publicKey = openssl_pkey_get_public($publicKeyPem);
        $keyDetails = $publicKey === false ? false : openssl_pkey_get_details($publicKey);

        return $keyDetails === false ? null : $algorithm->jwkMembers($keyDetails);
    }
}
