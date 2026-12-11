<?php

declare(strict_types=1);

namespace App\Services;

use Defuse\Crypto\Crypto;
use Illuminate\Contracts\Encryption\Encrypter;
use Laravel\Passport\Passport;
use Throwable;

/**
 * Resolve an opaque OAuth token string to its Passport access or refresh token id.
 *
 * Access tokens are verified JWTs (`jti`, see AccessTokenVerifierService); refresh tokens are Defuse-encrypted JSON
 * (league `BearerTokenResponse`). Used by RFC 7009 revocation (and later RFC 7662).
 */
final class OidcTokenLookupService
{
    public function __construct(
        private readonly Encrypter $encrypter,
        private readonly AccessTokenVerifierService $accessTokenVerifierService,
    ) {}

    /**
     * @return array{type: 'access_token'|'refresh_token', id: string, access_token_id: string, client_id: string}|null
     */
    public function resolve(string $token, ?string $tokenTypeHint = null): ?array
    {
        $hints = match ($tokenTypeHint) {
            'refresh_token' => ['refresh_token', 'access_token'],
            'access_token' => ['access_token', 'refresh_token'],
            default => ['access_token', 'refresh_token'],
        };

        foreach ($hints as $hint) {
            $resolved = $hint === 'refresh_token'
                ? $this->resolveRefreshToken($token)
                : $this->resolveAccessToken($token);

            if ($resolved !== null) {
                return $resolved;
            }
        }

        return null;
    }

    /**
     * The verified token's row, with the client taken from the row only after the signed
     * `client_id` matched it (RFC 7009 §2.1). A token issued before RFC 9068 is still
     * accepted here, verified by its Passport signature and its `aud` (then the client
     * id), so a client can revoke the grant of a token it obtained before the upgrade.
     * An expired token is accepted too: revoking it still revokes its refresh token.
     *
     * @return array{type: 'access_token', id: string, access_token_id: string, client_id: string}|null
     */
    private function resolveAccessToken(string $token): ?array
    {
        $record = $this->accessTokenVerifierService->verify($token, isExpiryChecked: false)
            ?? $this->accessTokenVerifierService->verifyLegacy($token);

        if ($record === null) {
            return null;
        }

        return [
            'type' => 'access_token',
            'id' => (string) $record->getKey(),
            'access_token_id' => (string) $record->getKey(),
            'client_id' => (string) $record->client_id,
        ];
    }

    /**
     * @return array{type: 'refresh_token', id: string, access_token_id: string, client_id: string}|null
     */
    private function resolveRefreshToken(string $token): ?array
    {
        if ($token === '') {
            return null;
        }

        try {
            $payload = Crypto::decryptWithPassword($token, Passport::tokenEncryptionKey($this->encrypter));
        } catch (Throwable) {
            return null;
        }

        /** @var array{refresh_token_id?: mixed, access_token_id?: mixed, client_id?: mixed}|null $decoded */
        $decoded = json_decode($payload, true);

        if (! is_array($decoded)) {
            return null;
        }

        $refreshTokenId = $decoded['refresh_token_id'] ?? null;
        $accessTokenId = $decoded['access_token_id'] ?? null;
        $clientId = $decoded['client_id'] ?? null;

        if (! is_string($refreshTokenId) || $refreshTokenId === '' || ! is_string($accessTokenId) || $accessTokenId === '' || ! is_string($clientId) || $clientId === '') {
            return null;
        }

        $record = Passport::refreshToken()->newQuery()->whereKey($refreshTokenId)->first(['id', 'access_token_id']);

        if ($record === null) {
            return null;
        }

        return [
            'type' => 'refresh_token',
            'id' => (string) $record->getKey(),
            'access_token_id' => (string) $record->access_token_id,
            'client_id' => $clientId,
        ];
    }
}
