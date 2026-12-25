<?php

declare(strict_types=1);

namespace App\Oidc;

use App\Enums\OidcScopeEnum;
use App\Models\Client;
use App\Services\ResourceIndicatorService;
use DateInterval;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\ClientCredentialsGrant;
use League\OAuth2\Server\RequestEvent;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use Psr\Http\Message\ServerRequestInterface;
use Qiick\Access\Contracts\PrincipalDirectoryContract;

/**
 * Passport's client_credentials grant (RFC 6749 §4.4), with the rules of agent and service
 * principals (#317) for a client that belongs to one:
 *
 * - the principal must be active at use time (PrincipalDirectoryContract::isActive(): not suspended, not
 *   expired, and every owner up its chain active). A suspended principal's client is revoked as
 *   well, but expiry fires no event, so the grant asks every time. Refused as `invalid_client`
 *   (RFC 6749 §5.2), the same answer as a wrong secret;
 * - the access token lives at most `oidc.agent_access_token_ttl`: there is no refresh token
 *   (§4.4.3), so a short lifetime bounds a leaked token.
 *
 * Application clients with client_credentials enabled keep the normal access-token lifetime.
 *
 * An agent token grants no Signaculum permission today. A surface that starts accepting one
 * must bound it by the owner with PrincipalCeiling::allows() (docs/oidc-profile.md).
 */
final class OidcClientCredentialsGrant extends ClientCredentialsGrant
{
    private ?string $resourceIndicator = null;

    public function __construct(
        private readonly PrincipalDirectoryContract $principalDirectory,
        private readonly DateInterval $principalAccessTokenTtl,
        private readonly ResourceIndicatorService $resourceIndicators,
    ) {}

    public function respondToAccessTokenRequest(
        ServerRequestInterface $request,
        ResponseTypeInterface $responseType,
        DateInterval $accessTokenTTL,
    ): ResponseTypeInterface {
        $this->resourceIndicator = null;

        return DB::transaction(fn (): ResponseTypeInterface => parent::respondToAccessTokenRequest($request, $responseType, $accessTokenTTL));
    }

    /**
     * Passport keeps its wildcard scope `*` for this grant. A resource server that calls `tokenCan()`
     * would read it as every permission, so only the scopes discovery lists are valid (RFC 6749 §3.3).
     * The token has no person as its subject, so the scopes that identify one are refused as well.
     *
     * @param  string|array<array-key, string>|null  $scopes
     *
     * @throws OAuthServerException `invalid_scope` for the wildcard, an unregistered scope or one that identifies a person
     */
    public function validateScopes(string|array|null $scopes, ?string $redirectUri = null): array
    {
        $validScopes = parent::validateScopes($scopes, $redirectUri);

        foreach ($validScopes as $scope) {
            if (OidcScopeEnum::tryFrom($scope->getIdentifier())?->isUserIdentity() !== false) {
                throw OAuthServerException::invalidScope($scope->getIdentifier(), $redirectUri);
            }
        }

        return $validScopes;
    }

    /**
     * @throws OAuthServerException `invalid_client` when the client's principal is not active
     */
    protected function validateClient(ServerRequestInterface $request): ClientEntityInterface
    {
        $client = parent::validateClient($request);
        $principalId = $this->principalIdOf($client);

        if ($principalId !== null && ! $this->principalDirectory->isActive($principalId)) {
            $this->getEmitter()->emit(new RequestEvent(RequestEvent::CLIENT_AUTHENTICATION_FAILED, $request));

            throw OAuthServerException::invalidClient($request);
        }

        $this->resourceIndicator = $this->resourceIndicators->fromTokenRequest($request, $client->getIdentifier());

        return $client;
    }

    protected function issueAccessToken(
        DateInterval $accessTokenTTL,
        ClientEntityInterface $client,
        ?string $userIdentifier,
        array $scopes = [],
    ): AccessTokenEntityInterface {
        if ($this->principalIdOf($client) !== null) {
            $accessTokenTTL = $this->shorterOf($accessTokenTTL, $this->principalAccessTokenTtl);
        }

        $accessToken = parent::issueAccessToken($accessTokenTTL, $client, $userIdentifier, $scopes);
        $this->resourceIndicators->bindAccessToken($accessToken, $this->resourceIndicator);

        return $accessToken;
    }

    private function principalIdOf(ClientEntityInterface $client): ?string
    {
        $principalId = Client::query()->whereKey($client->getIdentifier())->value('principal_id');

        return is_string($principalId) ? $principalId : null;
    }

    private function shorterOf(DateInterval $first, DateInterval $second): DateInterval
    {
        $now = new DateTimeImmutable;

        return $now->add($first) <= $now->add($second) ? $first : $second;
    }
}
