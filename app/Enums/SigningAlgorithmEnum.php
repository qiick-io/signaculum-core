<?php

declare(strict_types=1);

namespace App\Enums;

use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Signer\Ecdsa\Sha256 as EcdsaSha256;
use Lcobucci\JWT\Signer\Rsa\Sha256 as RsaSha256;

enum SigningAlgorithmEnum: string
{
    case RS256 = 'RS256';
    case ES256 = 'ES256';

    public function signer(): Signer
    {
        return match ($this) {
            self::RS256 => new RsaSha256,
            self::ES256 => new EcdsaSha256,
        };
    }

    /** @return array<string, int|string> */
    public function opensslOptions(): array
    {
        return match ($this) {
            self::RS256 => ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => (int) config('oidc.signing_key_bits')],
            self::ES256 => ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'],
        };
    }

    /**
     * The required RFC 7518 JWK members, in RFC 7638 thumbprint order.
     * Match the curve as well as the key family so a wrong key cannot be advertised.
     *
     * @param  array<string, mixed>  $details
     * @return array<string, string>|null
     */
    public function jwkMembers(array $details): ?array
    {
        return match ($this) {
            self::RS256 => isset($details['rsa']['e'], $details['rsa']['n'])
                ? ['e' => self::encode((string) $details['rsa']['e']), 'kty' => 'RSA', 'n' => self::encode((string) $details['rsa']['n'])]
                : null,
            self::ES256 => ($details['ec']['curve_name'] ?? null) === 'prime256v1'
                && isset($details['ec']['x'], $details['ec']['y'])
                    ? [
                        'crv' => 'P-256',
                        'kty' => 'EC',
                        'x' => self::encode(str_pad((string) $details['ec']['x'], 32, "\0", STR_PAD_LEFT)),
                        'y' => self::encode(str_pad((string) $details['ec']['y'], 32, "\0", STR_PAD_LEFT)),
                    ]
                    : null,
        };
    }

    public static function encode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }
}
