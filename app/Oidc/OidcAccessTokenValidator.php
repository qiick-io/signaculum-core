<?php

declare(strict_types=1);

namespace App\Oidc;

use App\Services\AccessTokenVerifierService;
use League\OAuth2\Server\AuthorizationValidators\AuthorizationValidatorInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Bearer token validation for Signaculum's own resource endpoints (userinfo), replacing
 * league's `BearerTokenValidator` in Passport's `ResourceServer`.
 *
 * {@see AccessTokenVerifierService} does the RFC 9068 §4 checks (`typ`, signature, `iss`,
 * `aud`, `exp`, claim shapes, the `jti` row bound to `client_id` and `sub`); a revoked row
 * is refused here. Tokens issued before RFC 9068 are refused.
 *
 * `sub` is the public subject, so the user and client come from the verified row. The
 * request attributes keep the names Passport's TokenGuard reads.
 */
final class OidcAccessTokenValidator implements AuthorizationValidatorInterface
{
    public function __construct(
        private readonly AccessTokenVerifierService $accessTokenVerifierService,
    ) {}

    public function validateAuthorization(ServerRequestInterface $request): ServerRequestInterface
    {
        $jwt = trim((string) preg_replace('/^\s*Bearer\s/i', '', $request->getHeaderLine('authorization')));

        if ($jwt === '') {
            throw OAuthServerException::accessDenied('Missing "Bearer" token');
        }

        $record = $this->accessTokenVerifierService->verify($jwt);

        if ($record === null || $record->revoked
            || ! in_array($record->getAttribute('resource_indicator'), [null, OidcAccessToken::defaultAudience()], true)) {
            throw OAuthServerException::accessDenied('Access token could not be verified');
        }

        return $request
            ->withAttribute('oauth_access_token_id', (string) $record->getKey())
            ->withAttribute('oauth_client_id', (string) $record->client_id)
            ->withAttribute('oauth_user_id', $record->user_id === null ? null : (string) $record->user_id)
            ->withAttribute('oauth_scopes', $record->scopes ?? []);
    }
}
