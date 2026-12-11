<?php

declare(strict_types=1);

namespace App\Oidc;

use DateTimeImmutable;
use Laravel\Passport\Passport;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\LooseValidAt;
use Lcobucci\JWT\Validation\Constraint\PermittedFor;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use League\OAuth2\Server\AuthorizationValidators\AuthorizationValidatorInterface;
use League\OAuth2\Server\CryptKeyInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use LogicException;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Bearer token validation for Signaculum's own resource endpoints (userinfo), replacing
 * league's `BearerTokenValidator` in Passport's `ResourceServer`.
 *
 * On top of league's signature, time and revocation checks, the resource server checks
 * what RFC 9068 §4 requires: header `typ` is `at+jwt`, `iss` is the issuer, and `aud`
 * contains this resource ({@see OidcAccessToken::defaultAudience()}).
 *
 * `sub` is now the public subject, so the user and client come from the token's database
 * row (found by the signed `jti`) instead of `sub` / `aud[0]`; the row must name the
 * signed `client_id`. The request attributes keep the names Passport's TokenGuard reads.
 */
final class OidcAccessTokenValidator implements AuthorizationValidatorInterface
{
    public function __construct(
        private readonly CryptKeyInterface $publicKey,
    ) {}

    public function validateAuthorization(ServerRequestInterface $request): ServerRequestInterface
    {
        $jwt = trim((string) preg_replace('/^\s*Bearer\s/i', '', $request->getHeaderLine('authorization')));

        if ($jwt === '') {
            throw OAuthServerException::accessDenied('Missing "Bearer" token');
        }

        try {
            $token = (new Parser(new JoseEncoder))->parse($jwt);
        } catch (Throwable $exception) {
            throw OAuthServerException::accessDenied('The access token is not a JWT', null, $exception);
        }

        $issuer = (string) config('oidc.issuer');
        $publicKeyContents = $this->publicKey->getKeyContents();

        if ($issuer === '' || $publicKeyContents === '') {
            throw new LogicException('The OIDC issuer and the Passport public key must be configured.');
        }

        if (! $token instanceof UnencryptedToken || ! (new Validator)->validate(
            $token,
            new SignedWith(new Sha256, InMemory::plainText($publicKeyContents, $this->publicKey->getPassPhrase() ?? '')),
            new LooseValidAt($this->wallClock()),
            new IssuedBy($issuer),
            new PermittedFor(OidcAccessToken::defaultAudience()),
        )) {
            throw OAuthServerException::accessDenied('Access token could not be verified');
        }

        // RFC 9068 §4: reject other JWTs from this issuer (id_token, logout_token).
        if ($token->headers()->get('typ') !== OidcAccessToken::TYPE) {
            throw OAuthServerException::accessDenied('The token is not an access token');
        }

        $claims = $token->claims();
        $tokenId = $claims->get('jti');
        $clientId = $claims->get('client_id');
        $record = is_string($tokenId) && $tokenId !== ''
            ? Passport::token()->newQuery()->whereKey($tokenId)->where('revoked', false)->first(['user_id', 'client_id'])
            : null;

        if ($record === null || ! is_string($clientId) || (string) $record->client_id !== $clientId) {
            throw OAuthServerException::accessDenied('Access token has been revoked');
        }

        $scope = $claims->get('scope');

        return $request
            ->withAttribute('oauth_access_token_id', $tokenId)
            ->withAttribute('oauth_client_id', $clientId)
            ->withAttribute('oauth_user_id', $record->user_id === null ? null : (string) $record->user_id)
            ->withAttribute('oauth_scopes', is_string($scope) && $scope !== '' ? explode(' ', $scope) : []);
    }

    private function wallClock(): ClockInterface
    {
        return new class implements ClockInterface
        {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable;
            }
        };
    }
}
