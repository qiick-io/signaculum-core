<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Responses\BearerTokenErrorResponse;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Services\Access\OrganisationPerimeterService;
use App\Services\ApiKeyAuthorizerService;
use App\Services\ApiKeyRepositoryService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Qiick\Access\Data\ActorContextData;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\Laravel\AccessContext;
use Qiick\ApiKeys\ApiKeyAuthenticationService;
use Qiick\ApiKeys\Exceptions\ApiKeyRejectionException;
use Qiick\ApiKeys\Http\BearerTokenService;
use Qiick\ApiKeys\Http\KeyContextService;
use Qiick\ApiKeys\TokenCodecService;
use Qiick\Audit\AuditContext;
use Qiick\Audit\Data\AuditActorData;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates Admin REST API requests with a Bearer API key, failing closed, through
 * qiick/laravel-api-keys' {@see ApiKeyAuthenticationService}: failed-attempt brake, format, lookup
 * by prefix filtered by IP, constant-time hash match, revoked and expired keys, the owner rule
 * ({@see ApiKeyAuthorizerService}), scopes, rate limits, then usage. Every refusal
 * keeps the package's RFC 6750 shape (`error`, `message`, `WWW-Authenticate`).
 *
 * Installation keys use the singleton `instance_service` principal and require their issuer
 * to retain instance access. Organisation keys use their owning member's live ceiling.
 *
 * Side effects: authenticates the acting admin on the separate `api-key` guard (never the
 * session guard), puts the key on the request as `apiKey`, records `last_used_*` (throttled by
 * the package), counts the key's rate limits and failed guesses per client address, and applies
 * the actor's locale when no supported `Accept-Language` was requested, and binds the key as the
 * qiick/laravel-access API actor (AccessContext).
 */
final class AuthenticateApiKeyMiddleware
{
    public function __construct(
        private readonly ApiKeyAuthenticationService $apiKeyAuthenticator,
        private readonly ApiKeyAuthorizerService $apiKeyAuthorizerService,
        private readonly ApiKeyRepositoryService $apiKeyRepository,
        private readonly TokenCodecService $tokenCodec,
        private readonly OrganisationPerimeterService $perimeter,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $presentedToken = (new BearerTokenService)->fromRequest($request);

        if ($presentedToken === null) {
            return BearerTokenErrorResponse::invalidToken(__('Missing API key.'));
        }

        try {
            $authentication = $this->apiKeyAuthenticator->authenticate(
                $presentedToken,
                KeyContextService::fromRequest($request, $this->organisationId($request, $presentedToken)),
            );
        } catch (ApiKeyRejectionException $rejection) {
            return $rejection->render();
        }

        /** @var ApiKey $apiKey */
        $apiKey = $authentication->record;
        // authorizeActor() already refused a key nobody can act as.
        $actingAdmin = $this->apiKeyAuthorizerService->actingAdminFor($apiKey);

        if ($actingAdmin === null) {
            return BearerTokenErrorResponse::invalidToken(__('API key owner may not use the API.'));
        }

        // Older clients still name the organisation. The header selects nothing: naming another one is refused.
        $namedOrganisationId = $request->header('X-Organisation-Id');

        if ($namedOrganisationId !== null && $namedOrganisationId !== $apiKey->organisation_id) {
            return ApiKeyRejectionException::invalidCredentialBinding()->render();
        }

        $request->attributes->set('apiKey', $apiKey);
        Auth::guard('api-key')->setUser($actingAdmin);
        Auth::shouldUse('api-key');
        // The verified actor for qiick/laravel-access: an API actor (no super-admin authority),
        // carried by the jobs this request queues.
        AccessContext::enter(new ActorContextData(ActorKindEnum::ApiKey, $actingAdmin, $apiKey->public_id));

        $apiKey->loadMissing(['ownerPrincipal', 'creator']);
        $ownerPrincipal = $apiKey->ownerPrincipal;

        if ($ownerPrincipal === null) {
            return BearerTokenErrorResponse::invalidToken(__('API key owner may not use the API.'));
        }

        AuditContext::bindCredential(new AuditActorData(
            causer: $ownerPrincipal,
            actorKind: ActorKindEnum::ApiKey->value,
            apiKeyId: $apiKey->public_id,
            apiKeyPrefix: $apiKey->key_prefix,
            apiKeyCreatedBy: $apiKey->creator?->subject,
            actorPrincipalPublicId: (string) $ownerPrincipal->getKey(),
            ownerPrincipalPublicId: (string) $ownerPrincipal->getKey(),
        ));

        // The global locale middleware ran before key auth; apply the actor's locale here.
        SetLocaleMiddleware::applyPrincipalLocale($request, is_string($actingAdmin->locale) ? $actingAdmin->locale : null);

        try {
            return $this->perimeter->withAdminCredential($apiKey, fn () => $next($request));
        } finally {
            AuditContext::clear();
        }
    }

    /**
     * The organisation the request acts in, from the server only: the route's organisation for a
     * tenant key, otherwise the stored binding, which confines every query of the request. An
     * installation key has none on any route.
     */
    private function organisationId(Request $request, #[\SensitiveParameter] string $presentedToken): ?string
    {
        $keyPrefix = $this->tokenCodec->prefixOf($presentedToken, now()->toDateTimeImmutable());
        $boundOrganisationId = $keyPrefix === null ? null : $this->apiKeyRepository->organisationForPrefix($keyPrefix);
        $organisation = $request->route('organisation');

        if ($boundOrganisationId === null || $organisation === null) {
            return $boundOrganisationId;
        }

        return $organisation instanceof Organisation ? $organisation->id : (string) $organisation;
    }
}
