<?php

declare(strict_types=1);

namespace App\Oidc;

use App\Models\Client;
use App\Models\User;
use App\Services\ActiveTokenUserService;
use App\Services\PendingAuthorizationService;
use App\Services\ResourceIndicatorService;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Bridge\AuthCodeRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * Passport's auth code repository, plus the OpenID Connect context (`nonce`,
 * `auth_time`, `sid`, `amr`, claims requested for the id_token) saved with each code so the token endpoint can put it in the id_token.
 *
 * Side effects: writes a `consent_granted` activity entry (client id and scope ids only).
 */
final class OidcAuthCodeRepository extends AuthCodeRepository
{
    public function __construct(
        private readonly PendingAuthorizationService $pendingAuthorizationService,
        private readonly ResourceIndicatorService $resourceIndicators,
        private readonly ActiveTokenUserService $activeTokenUsers,
    ) {}

    /**
     * Stores the code under the account lock, so a deactivation running meanwhile revokes it.
     *
     * @throws OAuthServerException `access_denied` when the account or its browser session is no longer active
     */
    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        DB::transaction(function () use ($authCodeEntity): void {
            $this->activeTokenUsers->lockActiveApprover($authCodeEntity->getUserIdentifier());
            $this->storeAuthCode($authCodeEntity);
        });
    }

    private function storeAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $clientId = $authCodeEntity->getClient()->getIdentifier();
        $authorizationContext = $this->pendingAuthorizationService->pull($clientId);
        $userId = $authCodeEntity->getUserIdentifier();
        $scopes = $authCodeEntity->getScopes();
        $scopeIds = array_values(array_map(
            static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(),
            $scopes,
        ));

        Passport::authCode()->forceFill([
            'id' => $authCodeEntity->getIdentifier(),
            'user_id' => $userId,
            'client_id' => $clientId,
            'scopes' => json_encode($scopes),
            'revoked' => false,
            'expires_at' => $authCodeEntity->getExpiryDateTime(),
            'nonce' => $authorizationContext->nonce,
            'auth_time' => $authorizationContext->authTime,
            'oidc_session_id' => $authorizationContext->oidcSessionId,
            'authentication_methods' => json_encode($authorizationContext->authenticationMethods),
            'is_acr_requested' => $authorizationContext->isAcrRequested,
            'id_token_claims' => json_encode($authorizationContext->idTokenClaims),
        ])->save();

        $resource = request()->attributes->get(ResourceIndicatorService::AUTHORIZATION_ATTRIBUTE);
        $this->resourceIndicators->remember(ResourceIndicatorService::AUTHORIZATION_CODES, $authCodeEntity->getIdentifier(), is_string($resource) ? $resource : null);

        $user = User::query()->find($userId);
        $application = Client::query()->find($clientId);
        $activity = activity()
            ->useLog('auth')
            ->event('consent_granted')
            ->withProperties([
                'client_id' => $clientId,
                'scopes' => $scopeIds,
            ]);

        if ($user !== null) {
            $activity->causedBy($user);
        }

        if ($application !== null) {
            $activity->performedOn($application);
        }

        $activity->log('Consent granted');
    }
}
