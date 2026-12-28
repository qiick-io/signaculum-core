<?php

declare(strict_types=1);

namespace App\Oidc;

use App\Services\ActiveTokenUserService;
use App\Services\PendingAuthorizationService;
use App\Services\ResourceIndicatorService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Bridge\DeviceCodeRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Entities\DeviceCodeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * Passport's device code repository, plus the OpenID Connect context (`auth_time`,
 * `sid`, `amr`) saved when the user approves so the token endpoint can put it in the
 * id_token (OIDC Core §2; RFC 8176). RFC 8628 has no `nonce`.
 *
 * Two invariants Passport leaves to chance are enforced in the database:
 * the first decision on a code is final, and a code yields tokens at most once.
 */
final class OidcDeviceCodeRepository extends DeviceCodeRepository
{
    public function __construct(
        private readonly PendingAuthorizationService $pendingAuthorizationService,
        private readonly ResourceIndicatorService $resourceIndicators,
        private readonly ActiveTokenUserService $activeTokenUsers,
    ) {}

    /** Pass the matched code's resource to the device consent page. */
    public function getDeviceCodeEntityByUserCode(string $userCode): ?DeviceCodeEntityInterface
    {
        $deviceCode = parent::getDeviceCodeEntityByUserCode($userCode);

        if ($deviceCode !== null) {
            request()->attributes->set(ResourceIndicatorService::AUTHORIZATION_ATTRIBUTE,
                $this->resourceIndicators->resourceFor(ResourceIndicatorService::DEVICE_CODES, $deviceCode->getIdentifier()));
        }

        return $deviceCode;
    }

    /**
     * @throws OAuthServerException when the code was already approved or denied: a
     *                              consent screen opened in another browser before that
     *                              decision must not overturn it or swap the user, and
     *                              `access_denied` when an approving account or its browser
     *                              session is no longer active
     */
    public function persistDeviceCode(DeviceCodeEntityInterface $deviceCodeEntity): void
    {
        if ($deviceCodeEntity->getUserIdentifier() === null) {
            parent::persistDeviceCode($deviceCodeEntity);

            return;
        }

        if (! $deviceCodeEntity->getUserApproved()) {
            $this->recordDecision($deviceCodeEntity);

            return;
        }

        // Under the account lock, so a deactivation running meanwhile revokes the approved code.
        DB::transaction(function () use ($deviceCodeEntity): void {
            $this->activeTokenUsers->lockActiveApprover($deviceCodeEntity->getUserIdentifier());
            $this->recordDecision($deviceCodeEntity);
        });
    }

    /**
     * @throws OAuthServerException when the code was already approved or denied
     */
    private function recordDecision(DeviceCodeEntityInterface $deviceCodeEntity): void
    {
        $attributes = [
            'user_id' => $deviceCodeEntity->getUserIdentifier(),
            'user_approved_at' => $deviceCodeEntity->getUserApproved() ? Date::now() : null,
        ];

        // Capture the approving browser session only when the user grants access.
        if ($deviceCodeEntity->getUserApproved()) {
            $authorizationContext = $this->pendingAuthorizationService->approvingSessionContext();

            $attributes['auth_time'] = $authorizationContext->authTime;
            $attributes['oidc_session_id'] = $authorizationContext->oidcSessionId;
            $attributes['authentication_methods'] = json_encode($authorizationContext->authenticationMethods);
        }

        $decidedRowCount = Passport::deviceCode()->newQuery()
            ->whereKey($deviceCodeEntity->getIdentifier())
            ->whereNull('user_id')
            ->update($attributes);

        if ($decidedRowCount === 0) {
            throw OAuthServerException::invalidRequest('device_code', 'The device code has already been approved or denied.');
        }
    }

    /**
     * Revoke the code after league has issued its tokens (RFC 8628 §3.5).
     *
     * @throws OAuthServerException when another exchange revoked it first, so two
     *                              concurrent polls cannot both deliver tokens. The losing
     *                              request's tokens are already stored but never sent.
     */
    public function revokeDeviceCode(string $codeId): void
    {
        $revokedRowCount = Passport::deviceCode()->newQuery()
            ->whereKey($codeId)
            ->where('revoked', false)
            ->update(['revoked' => true]);

        if ($revokedRowCount === 0) {
            throw OAuthServerException::invalidGrant();
        }
    }
}
