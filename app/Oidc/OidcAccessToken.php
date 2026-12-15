<?php

declare(strict_types=1);

namespace App\Oidc;

use App\Models\Client;
use App\Models\User;
use App\Services\AccessTokenKeyService;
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
 * - `aud` is the RFC 8707 resource approved for the grant or the userinfo endpoint (§3);
 * - `sub` is the user's public `subject`, the one id_tokens carry, never the primary key;
 *   for client_credentials it is the client id (§2.2);
 * - `scope` is space-separated and omitted when no scope was granted (§2.2.3). `scopes`
 *   (league's JSON array) stays one release for readers of the previous shape;
 * - header `kid` names the Passport public key that the JWKS publishes.
 *
 * Signed with Passport's private key, as before; {@see OidcAccessTokenValidator} checks it.
 */
final class OidcAccessToken extends AccessToken
{
    public const string TYPE = 'at+jwt';

    private CryptKeyInterface $signingKey;

    private ?string $resourceIndicator = null;

    /**
     * The resource for a grant without an explicit RFC 8707 target (RFC 9068 §3).
     *
     * @return non-empty-string
     */
    public static function defaultAudience(): string
    {
        return config()->string('oidc.provider_issuer').'/oauth/userinfo';
    }

    public function setResourceIndicator(string $resource): void
    {
        $this->resourceIndicator = $resource;
    }

    public function resourceIndicator(): ?string
    {
        return $this->resourceIndicator;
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

        $builder = $configuration->builder(ChainedFormatter::withUnixTimestampDates())
            ->withHeader('typ', self::TYPE)
            ->withHeader('kid', AccessTokenKeyService::kidFor($privateKeyContents, $this->signingKey->getPassPhrase() ?? ''))
            ->issuedBy($this->nonEmpty((string) config('oidc.provider_issuer')))
            ->permittedFor($this->nonEmpty($this->resourceIndicator ?? self::defaultAudience()))
            ->relatedTo($this->nonEmpty($this->subject($clientId)))
            ->identifiedBy($this->getIdentifier())
            ->issuedAt($issuedAt)
            ->canOnlyBeUsedAfter($issuedAt)
            ->expiresAt($this->getExpiryDateTime())
            ->withClaim('client_id', $clientId)
            ->withClaim('scopes', $scopes);

        // §2.2.3: `scope` is a non-empty scope-token list, so it is left out when nothing was granted.
        if ($scopes !== []) {
            $builder = $builder->withClaim('scope', implode(' ', $scopes));
        }

        return $builder->getToken($configuration->signer(), $configuration->signingKey())->toString();
    }

    /**
     * The user's public subject, or the client id for client_credentials (§2.2).
     *
     * Both are UUIDs from separate tables, so a consumer keying by (`iss`, `sub`) could
     * confuse a person with a machine only if one id were reused in the other table
     * (an import or explicit id). Issuance refuses that instead of minting such a token;
     * a soft-deleted user's subject stays reserved, since consumers may still know it.
     */
    private function subject(string $clientId): string
    {
        $userIdentifier = $this->getUserIdentifier();

        if ($userIdentifier === null) {
            if (User::withTrashed()->where('subject', $clientId)->exists()) {
                throw new LogicException('A client id is also a user subject.');
            }

            return $clientId;
        }

        $subject = User::query()->whereKey($userIdentifier)->value('subject');

        if (! is_string($subject)) {
            throw new LogicException('An access token user has no subject.');
        }

        if (Client::query()->whereKey($subject)->exists()) {
            throw new LogicException('A user subject is also a client id.');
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
