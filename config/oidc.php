<?php

declare(strict_types=1);

/*
 * OpenID Connect provider settings (protocol profile in the Signaculum design note).
 *
 * The qiick profile requires PKCE S256 on authorization code requests and a
 * nonce when the request uses the openid scope.
 */
return [

    /*
     * Issuer identifier (OIDC Core §2, Discovery §3): an https URL without a trailing
     * slash. It must stay stable: clients key their user identities on (iss, sub).
     */
    'provider_issuer' => rtrim((string) env('OIDC_ISSUER', env('APP_URL', 'http://localhost')), '/'),

    // The relying-party package owns these keys. Its routes stay off until
    // the upstream broker can configure a provider and manage account links.
    'issuer' => null,
    'client_id' => null,
    'client_secret' => null,
    'routes' => ['enabled' => false],
    'migrations' => ['load' => true],
    'users' => ['active_column' => 'is_active'],

    /*
     * Lifetime of an id_token in seconds. Clients validate it once, at login.
     */
    'id_token_ttl' => (int) env('OIDC_ID_TOKEN_TTL', 600),

    /*
     * Access-token lifetime as an ISO 8601 duration (Passport `tokensExpireIn`).
     * Default PT1H so `expires_in` on the token response is 3600 (RFC 9700 §2.2.1).
     * Personal access tokens keep Passport's own default; they are unused here.
     */
    'access_token_ttl' => (string) env('OIDC_ACCESS_TOKEN_TTL', 'PT1H'),

    /*
     * client_credentials access-token lifetime for agent and service principals (#317), as an
     * ISO 8601 duration. Short by default: a principal has no refresh token, and a suspension
     * revokes its tokens at once anyway. Never longer than access_token_ttl.
     */
    'agent_access_token_ttl' => (string) env('OIDC_AGENT_ACCESS_TOKEN_TTL', 'PT15M'),

    /*
     * Refresh-token lifetime as an ISO 8601 duration (Passport `refreshTokensExpireIn`).
     * Default P30D; Passport rotates refresh tokens on use (reuse → invalid_grant).
     */
    'refresh_token_ttl' => (string) env('OIDC_REFRESH_TOKEN_TTL', 'P30D'),

    /*
     * How long a rotated signing key stays in the JWKS, in hours, so id_tokens signed
     * just before a rotation still validate.
     */
    'signing_key_overlap_hours' => (int) env('OIDC_SIGNING_KEY_OVERLAP_HOURS', 24),

    /*
     * RSA modulus size of new signing keys.
     */
    'signing_key_bits' => 3072,

    'signing_algorithm' => env('OIDC_SIGNING_ALGORITHM', 'RS256'),

    // Passport encrypts authorization codes and refresh tokens with this secret.
    'token_encryption_key' => env('OIDC_TOKEN_ENCRYPTION_KEY'),

    /*
     * Lifetime of a back-channel `logout_token` in seconds (OIDC Back-Channel Logout §2.4).
     */
    'logout_token_ttl' => (int) env('OIDC_LOGOUT_TOKEN_TTL', 120),

    /*
     * HTTP timeout when POSTing a logout_token to a client's back-channel URI.
     */
    'backchannel_logout_timeout' => (int) env('OIDC_BACKCHANNEL_LOGOUT_TIMEOUT', 5),

    /*
     * Queue attempts for each back-channel logout delivery.
     */
    'backchannel_logout_tries' => (int) env('OIDC_BACKCHANNEL_LOGOUT_TRIES', 3),

    /*
     * Lifetime of a pushed authorization request URI in seconds (RFC 9126 §2.2).
     */
    'par_expires_in' => (int) env('OIDC_PAR_EXPIRES_IN', 60),

    'registration' => [
        'enabled' => env('OIDC_DYNAMIC_CLIENT_REGISTRATION_ENABLED', false) === true,
        'initial_access_token_hash' => (string) env('OIDC_INITIAL_ACCESS_TOKEN_SHA256', ''),
    ],

    'resource_indicators' => explode(' ', (string) env('OIDC_RESOURCE_INDICATORS', '')),
    'client_resource_indicators' => (array) json_decode((string) env('OIDC_CLIENT_RESOURCE_INDICATORS', '{}'), true),

    /*
     * Named rate limiters (S6). Values are attempts per minute; tests may lower them.
     */
    'rate_limits' => [
        'token_per_minute' => (int) env('OIDC_RATE_LIMIT_TOKEN', 60),
        'authorize_per_minute' => (int) env('OIDC_RATE_LIMIT_AUTHORIZE', 60),
        'end_session_per_minute' => (int) env('OIDC_RATE_LIMIT_END_SESSION', 30),
        'introspect_per_minute' => (int) env('OIDC_RATE_LIMIT_INTROSPECT', 60),
        'device_per_minute' => (int) env('OIDC_RATE_LIMIT_DEVICE', 60),
        'organisation_invitations_per_minute' => (int) env('OIDC_RATE_LIMIT_ORG_INVITATIONS', 10),
        'organisation_creations_per_hour' => (int) env('OIDC_RATE_LIMIT_ORG_CREATIONS', 10),
        'password_reset_per_minute' => (int) env('OIDC_RATE_LIMIT_PASSWORD_RESET', 5),
    ],

    /**
     * How long an organisation invitation email link stays valid.
     */
    'organisation_invitation_ttl_days' => (int) env('OIDC_ORG_INVITATION_TTL_DAYS', 7),

];
