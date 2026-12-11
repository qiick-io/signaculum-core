<?php

declare(strict_types=1);

namespace App\Oidc;

use App\Models\User;
use DateTimeImmutable;
use Laravel\Passport\Bridge\AccessToken;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use League\OAuth2\Server\CryptKeyInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use LogicException;
use SensitiveParameter;

/**
 * Passport access token serialised as an RFC 9068 JWT access token.
 *
 * - header `typ` is `at+jwt` (RFC 9068 §2.1);
 * - `iss`, `exp`, `aud`, `sub`, `client_id`, `iat` and `jti` are present (§2.2);
 * - `aud` is {@see self::defaultAudience()}: Signaculum supports no RFC 8707 `resource`
 *   parameter, so every token is for its own userinfo endpoint (§3, default resource);
 * - `sub` is the user's public `subject`, the one id_tokens carry, never the primary key;
 *   for client_credentials it is the client id (§2.2);
 * - `scope` is space-separated (§2.2.3). `scopes` (league's JSON array) stays one release
 *   for readers of the previous shape.
 *
 * Signed with Passport's private key, as before; {@see OidcAccessTokenValidator} checks it.
 */
final class OidcAccessToken extends AccessToken
{
    public const string TYPE = 'at+jwt';

    private CryptKeyInterface $signingKey;

    /**
     * The resource every access token is issued for (RFC 9068 §3): the userinfo endpoint.
     *
     * @return non-empty-string
     */
    public static function defaultAudience(): string
    {
        return config()->string('oidc.issuer').'/oauth/userinfo';
    }

    public function setPrivateKey(#[SensitiveParameter] CryptKeyInterface $privateKey): void
    {
        parent::setPrivateKey($privateKey);
        $this->signingKey = $privateKey;
    }

    public function toString(): string
    {
        $privateKeyContents = $this->signingKey->getKeyContents();

        if ($privateKeyContents === '') {
            throw new LogicException('The Passport private key is empty.');
        }

        $configuration = Configuration::forAsymmetricSigner(
            new Sha256,
            InMemory::plainText($privateKeyContents, $this->signingKey->getPassPhrase() ?? ''),
            InMemory::plainText('empty', 'empty'),
        );
        $clientId = $this->getClient()->getIdentifier();
        // Wall clock, like league's expiry and validator, so `exp` and `iat` agree.
        $issuedAt = new DateTimeImmutable;
        $scopes = array_map(fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(), $this->getScopes());

        return $configuration->builder(ChainedFormatter::withUnixTimestampDates())
            ->withHeader('typ', self::TYPE)
            ->issuedBy($this->nonEmpty((string) config('oidc.issuer')))
            ->permittedFor(self::defaultAudience())
            ->relatedTo($this->nonEmpty($this->subject() ?? $clientId))
            ->identifiedBy($this->getIdentifier())
            ->issuedAt($issuedAt)
            ->canOnlyBeUsedAfter($issuedAt)
            ->expiresAt($this->getExpiryDateTime())
            ->withClaim('client_id', $clientId)
            ->withClaim('scope', implode(' ', $scopes))
            ->withClaim('scopes', $scopes)
            ->getToken($configuration->signer(), $configuration->signingKey())
            ->toString();
    }

    private function subject(): ?string
    {
        $userIdentifier = $this->getUserIdentifier();

        if ($userIdentifier === null) {
            return null;
        }

        $subject = User::query()->whereKey($userIdentifier)->value('subject');

        if (! is_string($subject)) {
            throw new LogicException('An access token user has no subject.');
        }

        return $subject;
    }

    /**
     * @return non-empty-string
     */
    private function nonEmpty(string $value): string
    {
        if ($value === '') {
            throw new LogicException('An access token value that must not be empty is empty.');
        }

        return $value;
    }
}
