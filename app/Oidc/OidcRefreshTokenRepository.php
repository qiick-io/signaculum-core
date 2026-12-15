<?php

declare(strict_types=1);

namespace App\Oidc;

use App\Services\ResourceIndicatorService;
use Illuminate\Contracts\Events\Dispatcher;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;

/**
 * Keep the grant's RFC 8707 resource with the refresh token. Expired access-token
 * rows can be pruned while the corresponding refresh token is still active.
 */
final class OidcRefreshTokenRepository extends RefreshTokenRepository
{
    public function __construct(Dispatcher $events, private readonly ResourceIndicatorService $resourceIndicators)
    {
        parent::__construct($events);
    }

    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        parent::persistNewRefreshToken($refreshTokenEntity);

        $accessToken = $refreshTokenEntity->getAccessToken();
        $resource = $accessToken instanceof OidcAccessToken ? $accessToken->resourceIndicator() : null;

        $this->resourceIndicators->remember(ResourceIndicatorService::REFRESH_TOKENS, $refreshTokenEntity->getIdentifier(), $resource);
    }
}
