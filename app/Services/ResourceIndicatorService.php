<?php

declare(strict_types=1);

namespace App\Services;

use App\Oidc\OidcAccessToken;
use Illuminate\Database\Query\Builder;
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

    public const string AUTHORIZATION_CODES = 'oidc_auth_code_resources';

    public const string DEVICE_CODES = 'oidc_device_code_resources';

    public const string ACCESS_TOKENS = 'oidc_access_token_resources';

    public const string REFRESH_TOKENS = 'oidc_refresh_token_resources';

    /**
     * @param  array<array-key, mixed>  $parameters
     *
     * @throws OAuthServerException for ambiguous, malformed or unknown resources
     */
    public function requestedResource(array $parameters, string $encodedParameters = '', ?string $clientIdentifier = null): ?string
    {
        if (! array_key_exists('resource', $parameters)) {
            return null;
        }

        $resource = $parameters['resource'];

        if (! is_string($resource) || self::hasAmbiguousResourceParameters($encodedParameters) || ! $this->isAllowed($resource)) {
            throw self::invalidTarget();
        }

        if ($clientIdentifier !== null && ! $this->isAllowedForClient($resource, $clientIdentifier)) {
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
    public function fromTokenRequest(ServerRequestInterface $request, ?string $clientIdentifier = null): ?string
    {
        $parameters = $request->getParsedBody();

        return $this->requestedResource(is_array($parameters) ? $parameters : [], (string) $request->getBody(), $clientIdentifier);
    }

    /**
     * Omission inherits the approved target. An old code or refresh token with no
     * stored resource was approved for userinfo only.
     */
    public function forExistingGrant(string $clientIdentifier, ?string $requestedResource, ?string $grantedResource): ?string
    {
        $resource = $grantedResource ?? OidcAccessToken::defaultAudience();

        if (! $this->isAllowedForClient($resource, $clientIdentifier) || ($requestedResource !== null && $requestedResource !== $resource)) {
            throw self::invalidTarget();
        }

        return $grantedResource;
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

        $this->remember(self::ACCESS_TOKENS, $token->getIdentifier(), $resource);
        $token->setResourceIndicator($resource);
    }

    /** Store only explicit targets. The foreign key retires the metadata with its Passport row. */
    public function remember(string $table, string $identifier, ?string $resource): void
    {
        if ($resource !== null) {
            $this->query($table)->insert(['passport_id' => $identifier, 'resource' => $resource]);
        }
    }

    public function resourceFor(string $table, ?string $identifier): ?string
    {
        $resource = $this->query($table)->where('passport_id', $identifier)->value('resource');

        return is_string($resource) ? $resource : null;
    }

    public function query(string $table): Builder
    {
        return Passport::token()->getConnection()->table($table);
    }

    public static function invalidTarget(?string $redirectUri = null): OAuthServerException
    {
        return new OAuthServerException('The resource indicator is invalid or unavailable for this grant.', 0, 'invalid_target', redirectUri: $redirectUri);
    }

    /** Both the deployment and the registered client must be allowed to use an external audience. */
    public function isAllowedForClient(string $resource, string $clientIdentifier): bool
    {
        if ($resource === OidcAccessToken::defaultAudience()) {
            return true;
        }

        $clientResources = config()->array('oidc.client_resource_indicators')[$clientIdentifier] ?? [];

        return $this->isAllowed($resource) && is_array($clientResources) && in_array($resource, $clientResources, true);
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
