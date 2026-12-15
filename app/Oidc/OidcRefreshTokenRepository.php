<?php

declare(strict_types=1);

namespace App\Oidc;

use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;

/**
 * Keep the grant's RFC 8707 resource with the refresh token. Expired access-token
 * rows can be pruned while the corresponding refresh token is still active.
 */
final class OidcRefreshTokenRepository extends RefreshTokenRepository
{
    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        parent::persistNewRefreshToken($refreshTokenEntity);

        $accessToken = $refreshTokenEntity->getAccessToken();
        $resource = $accessToken instanceof OidcAccessToken ? $accessToken->resourceIndicator() : null;

        if ($resource !== null) {
            Passport::refreshToken()->newQuery()->whereKey($refreshTokenEntity->getIdentifier())
                ->update(['resource_indicator' => $resource]);
        }
    }
}
