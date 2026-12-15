<?php

declare(strict_types=1);

namespace App\Services;

use App\Oidc\OidcAccessToken;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use LogicException;
use Psr\Http\Message\ServerRequestInterface;

/**
 * RFC 8707 §2. Accept one exact resource from the operator's allowlist and enforce
 * the resource bound to an existing authorization grant when a token is requested.
 */
final class ResourceIndicatorService
{
    public const string AUTHORIZATION_ATTRIBUTE = 'oidc.authorized_resource';

    public const string CONSENT_SESSION_KEY = 'oidc.consent_resource';

    public const int MAX_LENGTH = 2048;

    /**
     * @param  array<array-key, mixed>  $parameters
     *
     * @throws OAuthServerException for ambiguous, malformed or unknown resources
     */
    public function requestedResource(array $parameters, string $encodedParameters = ''): ?string
    {
        if (! array_key_exists('resource', $parameters)) {
            return null;
        }

        $resource = $parameters['resource'];

        if (! is_string($resource) || self::hasAmbiguousResourceParameters($encodedParameters) || ! $this->isAllowed($resource)) {
            throw self::invalidTarget();
        }

        return $resource;
    }

    /** Detect duplicates and field aliases before PHP's form parser normalizes them. */
    public static function hasAmbiguousResourceParameters(string $encodedParameters): bool
    {
        $resourceCount = 0;

        foreach (explode('&', $encodedParameters) as $parameter) {
            $name = urldecode(explode('=', $parameter, 2)[0]);

            if ($name === 'resource') {
                $resourceCount++;

                continue;
            }

            $normalizedName = explode("\0", ltrim($name, ' '), 2)[0];

            if ($normalizedName === 'resource' || str_starts_with($normalizedName, 'resource[')) {
                return true;
            }
        }

        return $resourceCount > 1;
    }

    /** RFC 8707 §2.2 places the access-token resource in the form body. */
    public function fromTokenRequest(ServerRequestInterface $request): ?string
    {
        $parameters = $request->getParsedBody();

        return $this->requestedResource(is_array($parameters) ? $parameters : [], (string) $request->getBody());
    }

    /**
     * Omission inherits the approved target. An old code or refresh token with no
     * stored resource was approved for userinfo only.
     */
    public function forExistingGrant(?string $requestedResource, mixed $grantedResource): ?string
    {
        $resource = is_string($grantedResource) ? $grantedResource : OidcAccessToken::defaultAudience();

        if (! $this->isAllowed($resource) || ($requestedResource !== null && $requestedResource !== $resource)) {
            throw self::invalidTarget();
        }

        return is_string($grantedResource) ? $grantedResource : null;
    }

    /**
     * Passport has already created the access token row. Record the resource in the
     * issuance transaction and on the entity before the JWT and refresh token are built.
     */
    public function bindAccessToken(AccessTokenEntityInterface $token, ?string $resource): void
    {
        if ($resource === null) {
            return;
        }

        if (! $token instanceof OidcAccessToken) {
            throw new LogicException('Resource indicators require the OIDC access token entity.');
        }

        Passport::token()->newQuery()->whereKey($token->getIdentifier())->update(['resource_indicator' => $resource]);
        $token->setResourceIndicator($resource);
    }

    public static function invalidTarget(?string $redirectUri = null): OAuthServerException
    {
        return new OAuthServerException('The resource indicator is invalid or unavailable for this grant.', 0, 'invalid_target', redirectUri: $redirectUri);
    }

    private function isAllowed(string $resource): bool
    {
        if ($resource === OidcAccessToken::defaultAudience()) {
            return true;
        }

        return strlen($resource) <= self::MAX_LENGTH
            && filter_var($resource, FILTER_VALIDATE_URL) !== false
            && parse_url($resource, PHP_URL_SCHEME) === 'https'
            && parse_url($resource, PHP_URL_USER) === null
            && parse_url($resource, PHP_URL_PASS) === null
            && parse_url($resource, PHP_URL_FRAGMENT) === null
            && in_array($resource, config()->array('oidc.resource_indicators'), true);
    }
}
