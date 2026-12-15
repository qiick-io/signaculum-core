<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\OidcScopeEnum;
use App\Enums\SigningAlgorithmEnum;
use App\Policies\DynamicClientRegistrationPolicy;
use Illuminate\Support\Facades\Route;

/**
 * The OpenID Provider metadata (OpenID Connect Discovery 1.0 §3).
 *
 * It advertises exactly the qiick profile: authorization code (+ refresh), optional
 * client_credentials for opted-in confidential clients, PKCE S256, signed id_tokens,
 * query response mode. Clients (`qiick/laravel-oidc`) read every endpoint from here,
 * so a value that changes here is a wire-contract change.
 */
final class DiscoveryDocumentService
{
    public function __construct(
        private readonly SigningKeyService $signingKeyService,
        private readonly DynamicClientRegistrationPolicy $dynamicClientRegistrationPolicy,
    ) {}

    /**
     * @return array<string, string|bool|list<string>>
     */
    public function document(): array
    {
        $issuer = (string) config('oidc.provider_issuer');

        return [
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer.'/oauth/authorize',
            'device_authorization_endpoint' => $issuer.'/oauth/device/code',
            'token_endpoint' => $issuer.'/oauth/token',
            ...($this->dynamicClientRegistrationPolicy->isEnabled() && Route::has('oidc.register')
                ? ['registration_endpoint' => $issuer.'/oauth/register']
                : []),
            'userinfo_endpoint' => $issuer.'/oauth/userinfo',
            'introspection_endpoint' => $issuer.'/oauth/introspect',
            'revocation_endpoint' => $issuer.'/oauth/revoke',
            'pushed_authorization_request_endpoint' => $issuer.'/oauth/par',
            'end_session_endpoint' => $issuer.'/oauth/end-session',
            'jwks_uri' => $issuer.'/.well-known/jwks.json',
            'introspection_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
            'scopes_supported' => array_map(fn (OidcScopeEnum $scope): string => $scope->value, OidcScopeEnum::cases()),
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => [
                'authorization_code',
                'refresh_token',
                'client_credentials',
                'urn:ietf:params:oauth:grant-type:device_code',
            ],
            'subject_types_supported' => ['public'],
            // OIDC Discovery §3 requires advertising RS256. Migrations between
            // algorithms also advertise every published key, including staged keys.
            'id_token_signing_alg_values_supported' => array_values(array_unique([
                SigningAlgorithmEnum::RS256->value,
                ...array_column($this->signingKeyService->publicKeySet()['keys'], 'alg'),
            ])),
            'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post', 'none'],
            'revocation_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post', 'none'],
            'code_challenge_methods_supported' => ['S256'],
            'claims_supported' => [
                'iss', 'aud', 'exp', 'iat', 'auth_time', 'nonce', 'azp', 'sid', 'amr', 'acr',
                ...OidcClaimsService::SUPPORTED_USER_CLAIMS,
            ],
            'acr_values_supported' => [
                'urn:qiick:loa:pwd',
                'urn:qiick:loa:mfa',
            ],
            'claims_parameter_supported' => true,
            'request_parameter_supported' => false,
            'request_uri_parameter_supported' => false,
            // RFC 9126 §5: the server as a whole does not require PAR. Requiring it is
            // per client (RFC 9126 §6), set in Admin → Applications.
            'require_pushed_authorization_requests' => false,
            'backchannel_logout_supported' => true,
            'backchannel_logout_session_supported' => true,
            // OIDC Front-Channel Logout 1.0 §4 (OP metadata).
            'frontchannel_logout_supported' => true,
            'frontchannel_logout_session_supported' => true,
            // RFC 9207 §3: clients that see true require `iss` on authorize redirects.
            'authorization_response_iss_parameter_supported' => true,
        ];
    }
}
