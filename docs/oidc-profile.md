# Signaculum OpenID Connect profile

Wire contract for Signaculum as an OpenID Connect provider and for clients such as `qiick/laravel-oidc`. Update this page in every PR that changes discovery, tokens, claims, scopes or logout.

Issuer = `APP_URL` / `OIDC_ISSUER` without a trailing slash (`config/oidc.php`).

## Stability

The claim names, JSON types, and token formats documented in this profile are frozen. Changes are additive. A removal requires at least one minor release of overlap and an announcement in both the [CHANGELOG](../CHANGELOG.md) and the [upgrade guide](upgrade.md).

The `acr` vocabulary includes `urn:qiick:loa:pwd` and `urn:qiick:loa:mfa`. Future assurance levels may add values. Existing values retain their meaning.

- **Pending removal:** The access token's legacy `scopes` JSON array is deprecated and still emitted during the overlap. Clients reading scopes from the token should move to the RFC 9068 `scope` string, which contains space-separated scopes. The removal release has yet to be scheduled.
- **Planned:** The OIDC `picture` claim will be an optional URL string under the `profile` scope. Signaculum currently omits it.

## Endpoints

| Path                                | Methods                 | Notes                                                                                                                                                                            |
| ----------------------------------- | ----------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `/.well-known/openid-configuration` | `GET`                   | Discovery (`DiscoveryController`)                                                                                                                                                |
| `/.well-known/jwks.json`            | `GET`                   | Public signing keys (`JwksController`), `Cache-Control: public, max-age=300`                                                                                                     |
| `/oauth/authorize`                  | `GET`, `POST`           | Authorization request (GET or form-encoded POST, OIDC Core §3.1.2.1) + consent approve (`POST` with `auth_token`) / deny (`DELETE`); UI `resources/js/pages/oauth/authorize.tsx` |
| `/oauth/register`                   | `POST`                  | RFC 7591 client registration when enabled                                                                                                                                        |
| `/oauth/device`                     | `GET`                   | RFC 8628 user-code entry (`resources/js/pages/oauth/device/user-code.tsx`)                                                                                                       |
| `/oauth/device/code`                | `POST`                  | RFC 8628 device authorization endpoint (`device_authorization_endpoint`)                                                                                                         |
| `/oauth/device/authorize`           | `GET`, `POST`, `DELETE` | Device consent UI (`resources/js/pages/oauth/device/authorize.tsx`)                                                                                                              |
| `/oauth/token`                      | `POST`                  | Passport token endpoint; OIDC grant adds `id_token`                                                                                                                              |
| `/oauth/userinfo`                   | `GET`, `POST`           | Bearer access token; requires `openid` scope                                                                                                                                     |
| `/oauth/introspect`                 | `POST`                  | RFC 7662 introspection; confidential clients only (`client_secret_basic` / `_post`)                                                                                              |
| `/oauth/revoke`                     | `POST`                  | RFC 7009 token revocation (`revocation_endpoint`)                                                                                                                                |
| `/oauth/par`                        | `POST`                  | RFC 9126 Pushed Authorization Requests (`pushed_authorization_request_endpoint`); same client auth as the token endpoint                                                         |
| `/oauth/end-session`                | `GET`, `POST`           | RP-initiated logout (`end_session_endpoint`); confirmation when hint missing                                                                                                     |
| `/oauth/end-session/confirm`        | `POST`                  | User confirmation after the logout interstitial                                                                                                                                  |

`/oauth/token`, `/oauth/introspect`, `/oauth/revoke` and `/oauth/par` send the IETF `RateLimit-Policy` and `RateLimit` fields (draft-ietf-httpapi-ratelimit-headers-12) of their named limiter, for example `RateLimit-Policy: "oidc-token";q=60;w=60`. A `429` keeps `Retry-After`; the `X-RateLimit-*` headers there are deprecated.

Known limitation (`/oauth/authorize` form POST): session cookies use `SameSite=Lax`, so a cross-site RP POST carries no session cookie and the user is asked to sign in again.

## Discovery fields

Returned by `DiscoveryDocumentService` (cached one hour at the HTTP layer):

- `issuer`, `authorization_endpoint`, `device_authorization_endpoint`, `token_endpoint`, `userinfo_endpoint`, `introspection_endpoint`, `revocation_endpoint`, `pushed_authorization_request_endpoint`, `end_session_endpoint`, `jwks_uri`
- `registration_endpoint` when dynamic registration is enabled and an initial access token digest is configured.
- `introspection_endpoint_auth_methods_supported`: `client_secret_basic`, `client_secret_post` (no `none`)
- `scopes_supported`: `openid`, `profile`, `email`, `qiick.orgs`
- `response_types_supported`: `code`
- `response_modes_supported`: `query`
- `grant_types_supported`: `authorization_code`, `refresh_token`, `client_credentials`, `urn:ietf:params:oauth:grant-type:device_code`
- `subject_types_supported`: `public`
- `id_token_signing_alg_values_supported`: `RS256` plus the algorithms of published keys, including staged keys
- `token_endpoint_auth_methods_supported`: `client_secret_basic`, `client_secret_post`, `none`
- `revocation_endpoint_auth_methods_supported`: same as the token endpoint
- `code_challenge_methods_supported`: `S256`
- `claims_supported`: `iss`, `aud`, `exp`, `iat`, `auth_time`, `nonce`, `azp`, `sid`, `amr`, `acr`, plus user claims below
- `acr_values_supported`: `urn:qiick:loa:pwd`, `urn:qiick:loa:mfa`
- `claims_parameter_supported`: `true` (limited form, see [The `claims` parameter](#the-claims-parameter))
- `request_parameter_supported` / `request_uri_parameter_supported`: `false` (OIDC Request Objects are not implemented; PAR uses its own `request_uri` values — see below)
- `require_pushed_authorization_requests`: `false` (the server does not require PAR for every client; an application can require it for itself, see below)
- `backchannel_logout_supported`: `true`
- `backchannel_logout_session_supported`: `true`
- `frontchannel_logout_supported`: `true` (OIDC Front-Channel Logout 1.0 §4)
- `frontchannel_logout_session_supported`: `true`
- `authorization_response_iss_parameter_supported`: `true` (RFC 9207)

## Pushed Authorization Requests (RFC 9126)

`POST /oauth/par` (`application/x-www-form-urlencoded`) accepts the full authorization request (PKCE S256, `nonce` for `openid`, exact `redirect_uri`, scopes) with the same client authentication as `/oauth/token`. Validation happens **before** storage (table `signaculum_pushed_authorization_requests`; the standard `oauth_pushed_authorization_requests` name is reserved for `qiick/laravel-mcp-oauth`, #238). Success is HTTP 201 with `request_uri` (`urn:ietf:params:oauth:request_uri:…`) and short `expires_in` (`OIDC_PAR_EXPIRES_IN`, default 60s). The URI is single-use and bound to the pushing `client_id`.

`/oauth/authorize` then accepts `client_id` + that `request_uri`; other authorize parameters are ignored (RFC 9126 §4). Mismatched client, expired or reused URIs → HTTP 400 `invalid_request`. A non-PAR `request_uri` (for example a remote JAR URL) still yields `request_uri_not_supported` (#113). The OIDC `request` parameter stays `request_not_supported`. Rate limit: same named limiter as the token endpoint (`oidc-token`).

**Requiring PAR per application (RFC 9126 §6 `require_pushed_authorization_requests`).** Admin → Applications → “Require pushed authorization requests (PAR)” (column `oauth_clients.is_pushed_authorization_required`, default off). For such an application, `/oauth/authorize` without a PAR `request_uri` is refused with `error=invalid_request` on the registered `redirect_uri` (with `state` and `iss`); an unregistered `redirect_uri` gets HTTP 401 and no redirect. RFC 9126 defines no dedicated error code: `invalid_request` is RFC 6749 §4.1.2.1's “missing a required parameter” (`request_uri`). Public applications may require PAR too: it keeps the parameters off the front channel, but a public push is not client-authenticated.

**Login in the middle of a pushed request.** The `request_uri` is spent on its first use. When that use sends the browser to log in (no session, `prompt=login`, `max_age`), the expanded request is kept in that browser's session and the intended URL is `/oauth/authorize?client_id=…&request_uri=…`, so the pushed parameters never appear in the browser and only the session that spent the URI can finish it, also after `expires_in` has passed. `prompt` and `max_age` from the push are honoured like those of a plain request.

## Authorization response `iss` (RFC 9207)

Every redirect back to the client's `redirect_uri` — success (`code`) and error (`error`) — includes `iss` equal to discovery's `issuer` (no trailing slash). Internal redirects (for example guest → `/login`) and refusals that never leave Signaculum (unknown client, unregistered `redirect_uri` → HTTP 401) do not. Clients that read `authorization_response_iss_parameter_supported: true` must reject a callback without matching `iss` (mix-up defense).

## PKCE and nonce

- Interactive SSO uses the authorization code flow. Device authorization (RFC 8628) is available for opted-in clients (`/oauth/device`, `/oauth/device/code`).
- **PKCE S256 required for every client** (confidential included). `plain` is refused. Missing challenge → `invalid_request` redirect with `state`.
- **`nonce` required** on every `openid` authorization request. Echoed in the `id_token`. Missing or over 255 bytes → `invalid_request` redirect with `state`. PAR returns the same error before storing the request.
- The isolated OpenID Foundation suite server can accept confidential authorization requests that omit PKCE and nonce. See the [conformance setup](../conformance/README.md) and [CI results](conformance/openid.md).

## Client credentials (machine clients)

OAuth 2.0 client credentials (`grant_type=client_credentials`) is for **machine-to-machine** callers — jobs, MCP agents, service-to-service APIs — that need an access token **without a browser or end-user**.

| Prefer…                     | When…                                                                                                                           |
| --------------------------- | ------------------------------------------------------------------------------------------------------------------------------- |
| Authorization code (+ PKCE) | A person signs in (SSO into Externa, Excubia, …). Issues `id_token` / refresh; userinfo and `orgs` apply.                       |
| Client credentials          | No human is present. Access token only; **no** `id_token`, **no** refresh token, **no** userinfo / `sid` / back-channel logout. |

Opt-in per confidential application (Admin → Applications → “Allow client credentials”). Public clients cannot enable it. Passport already registers the grant; Signaculum only adds `client_credentials` to that client's `grant_types`. Dynamic registration stays out of scope.

A machine client can request the scopes in `scopes_supported`, except `openid`, `profile` and `email`: they identify a signed-in person, and this token has none. Those three, the wildcard `*` and any unknown scope answer `invalid_scope` (RFC 6749 §5.2).

### Agent and service principals (#317)

Admin → Agents creates an `agent` or `service` principal of an organisation (qiick/laravel-access `PrincipalDirectory::createService()`), optionally owned by a member's `user` principal, with its own confidential client whose only grant is `client_credentials` (no redirect URI, no password, no login). The client ID and secret are shown once.

- Tokens live `OIDC_AGENT_ACCESS_TOKEN_TTL` (default `PT15M`), never longer than `OIDC_ACCESS_TOKEN_TTL`; application clients keep the normal lifetime.
- The token endpoint checks the principal at use time (`PrincipalDirectory::isActive()`: not suspended, not expired, every owner active) and answers `invalid_client` otherwise (RFC 6749 §5.2).
- Suspending the principal, or deactivating its owner (leaving the organisation, account erasure, organisation deletion), revokes its client and every access token issued to it at once, logged as `suspended` in the `agents` activity log. Suspension is final.
- Tokens carry the client's ID as today; no new claim (the wire contract with `qiick/laravel-oidc` is unchanged).
- An agent token grants **no Signaculum permission**: userinfo needs a user, introspection answers only the token's own client, and the Admin API (`/api/v1`) accepts API keys only. Any future surface that accepts agent tokens must bound them by the owner with qiick/laravel-access `PrincipalCeiling::allows()` (an agent never exceeds its owner), as API keys do.
- Erasing the owner suspends the agent, renames the principal (laravel-access `AccessEraser`) and sets its client's name to `[erased]`.

## Device authorization (RFC 8628)

Opt-in per application (Admin → Applications → “Allow device authorization”). The client calls `POST /oauth/device/code`, shows `user_code` / `verification_uri` to the person, who signs in at `/oauth/device` and approves. The client then polls `POST /oauth/token` with `grant_type=urn:ietf:params:oauth:grant-type:device_code`. Passport owns the grant and storage (`oauth_device_codes`); Signaculum supplies the Inertia verification UI, discovery fields, and an `id_token` when `openid` was requested.

Device `id_token` rules (OIDC Core §2 / §3.1.3.6; RFC 8628 has no authorization-request `nonce`):

- Emits `auth_time`, `amr` and `sid` from the **approving browser session** (same sources as the authorization-code grant). Never invents or reuses stale values from another flow.
- Omits `nonce` (none exists on the device authorization request).
- Token polling errors follow RFC 8628 §3.5: `authorization_pending`, `slow_down`, `expired_token`, `access_denied`.
- User codes are 8 letters from a 20-letter alphabet (about 34.6 bits, RFC 8628 §6.1). User-code entry (`/oauth/device`, `/oauth/device/authorize`) and `/oauth/device/code` share the `oidc-device` limiter, per IP and, when signed in, per account (§5.1).
- The token endpoint returns `slow_down` when a pending code is polled faster than `interval` (5 s), `expired_token` after the 10-minute lifetime, `access_denied` after a denial, and refuses a code presented by another client. A code yields tokens once; the first approval or denial is final.
- Device approval uses the same web gates as `/oauth/authorize` (deactivated user, organisation MFA enrollment). The organisation MFA gate runs again on the approving `POST`; a refused approval leaves the code pending and sends the user to enroll, then back to code entry. Denying is never gated.

## `prompt` and `max_age`

- **`prompt`**: `none` returns `login_required` / `consent_required` without interaction; `login` forces a fresh Signaculum credential check; `consent` always shows the consent screen. Space-separated values are accepted; `none` wins over the others.
- **`max_age`** (OIDC Core §3.1.2.1, `EnforceMaximumAuthenticationAgeMiddleware`): when the elapsed seconds since session `auth_time` exceed `max_age` (or `auth_time` is unknown), the user must re-authenticate. With `prompt=none` the client receives `login_required` (with `state` and `iss`) **without** ending the Signaculum session. Otherwise the browser is sent to login with the authorize URL as `url.intended`. An interactive login satisfies `max_age` on the redirect back to that authorization request, including `max_age=0`. When `max_age` was sent, the `id_token` always includes `auth_time`.
- **Re-authentication ≠ SSO logout.** `max_age` and `prompt=login` clear only the local web login (`oidc.reauthenticating`): no back-channel fan-out, same `sid`. A real Signaculum logout still ends SSO sessions.

## Claims per scope

User claims come from `OidcClaimsService` (same values wherever they appear). Empty optional claims are omitted, never sent as empty strings.

**Where they go (OIDC Core §5.4, changed 2026-11-23, #262).** Every Signaculum flow that returns an `id_token` also issues an access token, so the claims of the `profile` and `email` scopes are released at **userinfo only**. The `id_token` carries them only when the [`claims` parameter](#the-claims-parameter) asks for them in its `id_token` member. `orgs` (`qiick.orgs`, a qiick scope outside §5.4) stays in the `id_token` as well as in userinfo. Clients must read profile and email claims from userinfo (`qiick/laravel-oidc` does with `userinfo => true`, its default).

| Scope        | Claims                                                                                                                                                                                                                                                                                                    |
| ------------ | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| _(always)_   | `sub` (opaque UUIDv7 on `users.subject`, not the DB id)                                                                                                                                                                                                                                                   |
| `profile`    | `name`, `given_name` (`users.first_name`), `family_name` (when `users.last_name` is set), `preferred_username` (when `users.username` is set; omitted otherwise — RPs must key on `sub`, not `preferred_username`, which can change), `locale` (BCP 47, when set), `updated_at` (Unix timestamp when set) |
| `email`      | `email`, `email_verified`                                                                                                                                                                                                                                                                                 |
| `qiick.orgs` | `orgs`: `[{ id, slug, roles }]` (roles `owner` / `admin` / `member` / `billing`; empty list when the user has no memberships; sorted by `slug`)                                                                                                                                                           |

**Supported `profile` claims.** Signaculum releases only the `profile` claims it stores: `name`, `given_name`, `family_name`, `preferred_username`, `locale`, `updated_at`. Signaculum currently omits `middle_name`, `nickname`, `profile`, `picture`, `website`, `gender`, `birthdate` and `zoneinfo` because it holds no such data, and OIDC Core §5.4 asks for claims only when available. The conformance suite's `oidcc-scope-profile` warns about the missing ones.

### The `claims` parameter

OIDC Core §5.5, in a limited form (`ClaimsRequestData`):

- Members `userinfo` and `id_token`; any other member is ignored.
- Only the user claims of the table above, plus `acr` in `id_token`; unknown claims are ignored.
- `essential` is accepted. Every known claim the user has a value for is released, so essential and voluntary claims behave the same. `value` and `values` are ignored.
- Each requested claim adds its scope to the request (`name` → `profile`, `email` → `email`, `orgs` → `qiick.orgs`), so the consent screen names it and the access token carries it.
- A `claims` value that is not a JSON object is ignored.

**Id-token-only** (from `IdTokenService`, not scope-gated): `iss`, `aud`, `azp`, `iat`, `exp` (TTL `OIDC_ID_TOKEN_TTL`, default 600s), optional `nonce`, `auth_time` when known (and **always** when the authorization request carried `max_age`), **`sid`** (per-browser session id, stable within the Laravel session, regenerated at login), **`amr`** (always present; RFC 8176), optional **`acr`** (only when requested).

#### `amr` (RFC 8176)

Always emitted on the `id_token` from methods recorded at login (`AuthenticationContextService`, session key `oidc.authentication_methods`, copied onto the auth code):

| Value | When                                                                                                  |
| ----- | ----------------------------------------------------------------------------------------------------- |
| `pwd` | Password authentication (also the fallback when a signed-in session has no recorded method)           |
| `otp` | Fortify TOTP or recovery-code challenge                                                               |
| `hwk` | Passkey whose credential transports include a hardware channel (`usb` / `nfc` / `ble` / `smart-card`) |
| `swk` | Passkey without a hardware transport (platform / hybrid)                                              |
| `mfa` | Two independent factors, including a passkey with user verification                                   |

An email sign-in code uses the `pwd` fallback and stays at single-factor assurance. A subsequent Fortify TOTP or recovery-code challenge contributes `otp` and the session retains `urn:qiick:loa:pwd`. [NIST SP 800-63B-4 §3.1.3.1](https://pages.nist.gov/800-63-4/sp800-63b.html#out-of-band-verifiers)

A passkey sign-in with user verification emits `hwk` or `swk` plus `mfa`. The verification evidence comes from the signed WebAuthn assertion for this sign-in. An assertion with user presence alone contributes only `hwk` or `swk`. The current sign-in options request required user verification. [WebAuthn §7.2](https://www.w3.org/TR/webauthn-3/#sctn-verifying-assertion)

A remember-me **recaller** login (session restored from the cookie, `Auth::viaRemember()`) does **not** record a fresh `pwd`: the user did not type a password on that request. Interactive password login with the "remember me" checkbox still records `pwd` as usual. When the recaller leaves the session without recorded methods, `amr` falls back to `pwd` as for any other unsigned method list.

#### Organisation MFA requirement

An organisation owner/admin may set **Members must use two-factor authentication** (`organisations.is_mfa_required`). Before `/oauth/authorize` or an RFC 8628 device approval can complete, a member of such an organisation must:

1. **Enrol** [TOTP](./two-factor-setup.md) or a passkey (otherwise redirect to Settings → Security, intended URL preserved).
2. **Prove MFA in this session's `amr`** (RFC 8176) with `mfa`. Single-factor sessions step up through local reauthentication with the same `sid`, then resume authorization. During step-up, sign in with a password and authenticator or a passkey with user verification. The login page explains why an email code cannot satisfy the requirement.

Both the consent screen and the approving request are checked, so a requirement switched on while a consent screen is open still applies. Denying is never gated.

With `prompt=none` (OIDC Core §3.1.2.1 / §3.1.2.6), an unsatisfied organisation MFA requirement returns `interaction_required` (with `state` and `iss`) **without** ending the Signaculum session or showing UI. The device flow has no `prompt` parameter, so a device approval always gets the interactive path: the code is left pending (the device keeps polling `authorization_pending`) and the user goes to enrolment or step-up and then back to `/oauth/device` code entry.

User-verified passkey sign-in satisfies organisation MFA. Instance-wide `two_factor_required` remains a separate setting.

#### `acr` (OIDC Core §2 / §5.1)

Emitted **only** when the authorization request includes a non-empty `acr_values` parameter or a `claims` JSON object that asks for `id_token.acr`. Discovery lists `acr_values_supported`.

| Value               | When                                                                                                               |
| ------------------- | ------------------------------------------------------------------------------------------------------------------ |
| `urn:qiick:loa:pwd` | Single-factor assurance, including password or email-code sign-in and a passkey assertion with user presence alone |
| `urn:qiick:loa:mfa` | Multi-factor assurance, including passkey sign-in with user verification (`amr` includes `mfa`)                    |

Person names follow OIDC Core 5.1 (approved 2026-11-06). Clients with `first_name` / `last_name` columns use `given_name` / `family_name` when present (`PersonNameData` in `qiick/laravel-oidc`).

## Dynamic client registration

When the operator enables registration and configures the initial access token digest, discovery advertises `registration_endpoint`. Send an initial bearer token and JSON to `POST /oauth/register`. The endpoint accepts `client_name`, `redirect_uris`, `token_endpoint_auth_method`, `grant_types`, `response_types` and `scope`. The default client uses `client_secret_basic` and `authorization_code`. Public clients request `none`. Use `grant_types: ["authorization_code", "refresh_token"]` to enable refresh. Registered clients use PKCE S256 and can request a subset of the provider's [standard scopes](#claims-per-scope). See [client setup](clients.md#dynamic-client-registration). [RFC 7591 §§2–3](https://www.rfc-editor.org/rfc/rfc7591.html#section-2)

## Resource indicators

Set `OIDC_RESOURCE_INDICATORS` to a space-separated list of exact HTTPS resource URLs and `OIDC_CLIENT_RESOURCE_INDICATORS` to a JSON object mapping each permitted client ID to its resource URLs. An external target must appear in both lists. The userinfo endpoint remains available as the default. Signaculum permits one `resource` per request and returns `invalid_target` for repeated, unavailable, malformed or mismatched values. [RFC 8707 §2](https://www.rfc-editor.org/rfc/rfc8707.html#section-2)

- Include `resource` at authorization or PAR for authorization-code grants. The consent screen shows the exact resource. An active access token can supply existing consent for the same client, resource, and scopes. Code exchange and refresh inherit the grant's audience. A request that repeats the resource must match the granted URI exactly.
- Include `resource` when requesting the device code. The decision screen shows the target and token exchange and refresh inherit it. Client-credentials requests select their target at the token endpoint.
- Resource-targeted access tokens carry the selected URI as their single audience. Introspection reports it while that target is allowed for the client. Removing a target from either allowlist makes introspection inactive and prevents refresh tokens from minting access for that target. The userinfo endpoint accepts its own audience.

## Token lifetimes

| Token           | Config / env                                        | Default          | Notes                                                                                                             |
| --------------- | --------------------------------------------------- | ---------------- | ----------------------------------------------------------------------------------------------------------------- |
| Access token    | `oidc.access_token_ttl` / `OIDC_ACCESS_TOKEN_TTL`   | `PT1H` (1 hour)  | ISO 8601 duration → Passport `tokensExpireIn`; token response `expires_in` matches (3600).                        |
| Refresh token   | `oidc.refresh_token_ttl` / `OIDC_REFRESH_TOKEN_TTL` | `P30D` (30 days) | Sliding on each successful refresh; Passport rotates the refresh token (reuse → `invalid_grant`, family revoked). |
| Personal access | Passport default                                    | unchanged        | Signaculum does not issue PATs; `personalAccessTokensExpireIn` is not set.                                        |

RFC 9700 §2.2.1 / §2.2.2: short-lived access tokens, refresh rotation with reuse detection.

### Token families and reuse detection

Every access and refresh token issued from an authorization code or a device code, or refreshed from one of its tokens, belongs to the token family rooted in that authorization code or device code.

- **Replayed code** (RFC 6749 §4.1.2, RFC 9700 §4.5): presenting a redeemed authorization code or device code again revokes the whole family, then answers `invalid_grant`. A device code is single use (RFC 8628 §3.5), so two parallel polls of an approved device code count as a replay.
- **Reused refresh token** (RFC 9700 §4.14.2): presenting a refresh token that was already rotated or revoked revokes the whole family, then answers `invalid_grant`. The server cannot tell the attacker from the legitimate client, so both have to authorize again. This also applies to a client that refreshes the same token twice in parallel: send one refresh at a time.
- Device code tokens have their own family, rooted in the device code: device clients are usually public, and RFC 9700 §2.2.2 requires reuse detection for their rotated refresh tokens. Client credentials tokens have no refresh token, so no family.
- **`passport:purge`** (any options) keeps what reuse detection needs, and no more:
    - a live family keeps its code (or device code) row and every rotated access / refresh pair whose refresh token is not yet past its expiry plus the retention (`--hours`, 7 days by default). An older rotated refresh token is refused as expired anyway, so its pair is deleted; an active session keeps the refreshes of about 37 days;
    - a family with no usable token left (revoked, or expired past the retention, whatever the options) is deleted whole;
    - rows outside a family are purged as Passport does;
    - `--hours` must be 0 or more: a negative retention would delete rotated refresh tokens that can still be presented.

    Scheduling it (for example `Schedule::command('passport:purge')->hourly()`) is safe.

## Token response

Authorization code exchange (Passport + `IdTokenResponse`):

- Always: `token_type`, `expires_in` (seconds from `OIDC_ACCESS_TOKEN_TTL`, default 3600), `access_token`, `refresh_token` (when issued)
- `id_token` when the grant included `openid` (JWT, `typ=JWT`, `alg` and `kid` of the active signing key)
- Refresh-token grants do **not** mint a new `id_token`; they return a new refresh token (rotation) and the same access-token `expires_in`
- Redeeming a code records a `client_sessions` row for `(user, client, sid)` used later by back-channel logout

Access token (RFC 9068 JWT profile, signed RS256 with the Passport key):

- Header `typ=at+jwt` (§2.1) and `kid` = the RFC 7638 thumbprint of the Passport public key, which the JWKS publishes
- Claims (§2.2): `iss`, `aud` = `<issuer>/oauth/userinfo`, `sub` (the same public subject UUID as the `id_token`; the client id for client credentials), `client_id`, `scope` (space-separated, omitted when no scope was granted, §2.2.3), `iat`, `nbf`, `exp`, `jti`. The legacy `scopes` JSON array is deprecated under the [stability policy](#stability)
- Subject namespaces: user subjects and client ids are both UUIDs from separate tables. Issuance refuses a token when a client id is also a user subject, soft-deleted users included (or the reverse), so a consumer keying by (`iss`, `sub`) never confuses a person with a machine, even after an import with explicit ids
- `aud` is the [resource indicator](#resource-indicators) chosen for the grant. Grants without an explicit resource retain the userinfo endpoint as their audience. `auth_time`, `acr` and `amr` are ID token claims.
- Every endpoint that accepts an access token (userinfo, introspection, revocation) verifies it first, on the JSON as signed (`aud` a string or an array of strings, NumericDate `exp` / `iat` / `nbf`) (`AccessTokenVerifierService`): `typ` `at+jwt` or `application/at+jwt` (case-insensitive), the Passport RS256 signature, `iss`, [`aud`](#resource-indicators) (compared with the audience stored for the token), `exp` (required), `iat`, `sub` and `client_id`. The `jti` row must belong to the signed `client_id`, and `sub` must be that row's user subject (or the client id). Userinfo also refuses a revoked row or an expired row (§4)
- **Upgrade:** access tokens issued before this change (Passport's `typ=JWT`, `aud` = client id, `sub` = internal user id) stop working at userinfo and introspect as `{"active": false}`. Clients get a new token by refreshing (refresh tokens are unchanged). Revoking an old token still works when it has exactly the old shape (`typ` `JWT`, `aud` the client id as one string, no `iss` or `client_id`): it is verified by its Passport signature and its `aud`, and revokes the access and refresh token pair. After a Passport key rotation, revoke through the refresh token

Client credentials exchange:

- Always: `token_type`, `expires_in`, `access_token`
- Never: `id_token`, `refresh_token`

## Token introspection (RFC 7662)

`POST /oauth/introspect` with `application/x-www-form-urlencoded`:

- **Caller:** confidential client only (`client_secret_basic` or `client_secret_post`). Public clients and bad secrets → HTTP 401 `invalid_client`
- **Body:** `token` (required), optional `token_type_hint` (`access_token` / `refresh_token`)
- **Active token:** JSON with `active: true` plus `scope`, `client_id`, `username` (email), `token_type` (`Bearer` or `refresh_token`), `exp`, `iat` (access tokens), `sub` (OIDC subject UUID), `aud` (access tokens), `iss` — only when the token was issued to the calling client (`client_id` match). Another client's token is treated as inactive (RFC 7662 §2.2 / §4).
- **Inactive / unknown / revoked / expired / foreign client:** `{ "active": false }` only (no reason leaked)
- An access token is verified as above, signed `exp` / `iat` / `nbf` window included, before its `jti` is trusted; a token outside that window or a forged, legacy or foreign-client token is inactive
- `aud` of an access token is the same audience as its JWT (`<issuer>/oauth/userinfo`); `sub` of a client-credentials token is its client id
- Out of scope for this endpoint: DPoP

## Token revocation (RFC 7009)

`POST /oauth/revoke` (`application/x-www-form-urlencoded`):

- Required: `token` (access or refresh token string)
- Optional: `token_type_hint` = `access_token` | `refresh_token`
- Client auth: `client_secret_basic`, `client_secret_post`, or `client_id` alone for public clients (`none`)
- Success and unknown/foreign tokens: HTTP 200 with an empty JSON array body (`[]`) and `Cache-Control: no-store` (no probing oracle)
- Invalid client credentials: HTTP 401 `invalid_client`
- Revoking either half of a grant also revokes the paired access and refresh tokens

## Logout

### Client registration fields

On `oauth_clients` (beside Passport's columns):

- `post_logout_redirect_uris` (JSON array, default `[]`): exact-match only; each one an absolute https URL (http only for localhost / 127.0.0.1), no fragment, no user name or password, no wildcard. Set in Admin → Applications (one per line) or `post_logout_redirect_uris` on `POST /api/v1/applications`. An update that leaves the field out keeps the registered list; only an explicit empty list clears it
- `backchannel_logout_uri` (nullable string): absolute HTTPS endpoint without credentials or a fragment. The outbound URL guard checks it at registration and again at delivery. Private destinations require an operator opt-in. Delivery pins the resolved address and never follows redirects.
- `is_backchannel_logout_session_required` (boolean, default `true`): when true, the `logout_token` always carries `sid`
- `frontchannel_logout_uri` (nullable string): absolute https URL (http only for localhost); exact value; no fragment, no user name or password. An update that leaves it (or the flag below) out keeps the stored value; only an explicit empty value clears it
- `is_frontchannel_logout_session_required` (boolean, default `true` for new clients): when true, the iframe URL includes `iss` and `sid` (Front-Channel Logout 1.0 §2–§3). Existing clients keep their saved setting.

### RP-initiated logout

`GET|POST /oauth/end-session`:

- `id_token_hint`: signature + `iss` + `aud` validated against the stored public key for the token's `kid`, including retired keys outside the JWKS window. **Expiry is ignored**. The hint must have the id_token shape: header `typ` `JWT` or absent (RFC 8725 §3.11), `iat` and `exp` present, and none of another profile's claims (`events` of a `logout_token`, `client_id` or `scope` of an access token). An access token or a `logout_token` is refused
- `client_id`: optional when the hint has a single audience; required to validate `post_logout_redirect_uri`
- `post_logout_redirect_uri`: must match a registered URI exactly; otherwise HTTP 400 (no open redirect)
- `state`: echoed on the post-logout redirect when present
- Confirmation page (`oauth/logout`) when the hint is missing, forged, or belongs to another user than the signed-in one
- Ends the Signaculum web session and fans out back-channel logout
- When any client for the browser `sid` has `frontchannel_logout_uri`, renders `oauth/frontchannel-logout` with one hidden iframe per such client, then continues to the post-logout redirect (or login). CSP `frame-src` allows those RP origins on that page only.

### Front-channel logout

OIDC Front-Channel Logout 1.0: the OP logout interstitial loads each registered `frontchannel_logout_uri` in a hidden iframe. When `is_frontchannel_logout_session_required` is true, both `iss` and `sid` are appended (existing query retained). Triggers: RP-initiated end-session / confirm, and Signaculum web logout in the End-User browser. Admin deactivation of another user remains back-channel only (no User Agent of the target).

### Back-channel logout

Queued `SendBackChannelLogoutJob` (retries/backoff) POSTs `application/x-www-form-urlencoded` with `logout_token` to each client's URI.

`logout_token` (OIDC Back-Channel Logout 1.0 §2.4):

- Header: `typ=logout+jwt`, `alg` and `kid` of the active signing key
- Claims: `iss`, `aud` = client_id, `iat`, `exp` (`OIDC_LOGOUT_TOKEN_TTL`, default 120s), unique `jti`, `events` = `{"http://schemas.openid.net/event/backchannel-logout": {}}`, `sid` and/or `sub`, **never** `nonce`
- Triggers: Signaculum logout, end-session, sign out of other browsers, single-browser sign-out (that `sid` only), remove access for a client, account deactivation (console, Admin API, LDAP sync)
- One failing client never blocks the others (separate jobs); each job retries with backoff (`OIDC_BACKCHANNEL_LOGOUT_TRIES`, default 3)
- Jobs are queued only after the database transaction that ends the session commits. An account deactivation closes the sessions and queues the logouts in one transaction: if any step fails, nothing is deactivated, no client is notified, and the admin can deactivate again
- One job per client and `sid` (or `sub` without `sid`) while it is queued: the same logout dispatched twice is sent once. Clients still treat a repeated `logout_token` as a no-op (unique `jti`). The uniqueness lock is taken when the job is dispatched, inside the transaction: in the few milliseconds before that transaction commits or rolls back, a second dispatch of the same logout from another request is dropped, so if the first transaction then rolls back that logout is not sent. A lock whose job vanished without failing (`queue:clear`) expires after one hour
- With `QUEUE_CONNECTION=sync` (conformance runs, small installs without a worker) each logout runs inline in the request, after the commit: a failing client is tried `OIDC_BACKCHANNEL_LOGOUT_TRIES` times at once, then the failure is logged and the next client is notified. There is no backoff, and each attempt can wait `OIDC_BACKCHANNEL_LOGOUT_TIMEOUT` seconds, so production should run a queue worker

## Signing keys / JWKS

- RS256 (3072-bit RSA, default) and ES256 (P-256). The stored algorithm selects the signer and public JWK. The `kid` is an RFC 7638 JWK thumbprint.
- Rotation publishes the successor for one hour before activation. Retired keys stay in the JWKS for `OIDC_SIGNING_KEY_OVERLAP_HOURS` (default 24), then remain stored for logout hint validation. Activation clears the previous private key. See [Key rotation and backup](./key-rotation-and-backup.md).
- The JWKS also publishes the Passport public key (last, `use=sig`, `alg=RS256`, its own `kid`) so resource servers can verify RFC 9068 access tokens (§4). It is not a signing key for id_tokens: `id_token_signing_alg_values_supported` and `id_token_hint` validation use the signing keys only. Rotating it (`passport:keys --force`) invalidates every issued access token. Most clients still use introspection or userinfo. WebAuthn algorithms are managed upstream.

## Errors

| Situation                                                                                                                                    | Behaviour                                                                                  |
| -------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------ |
| PKCE / nonce / consent deny / `prompt=none` without session / `max_age` exceeded with `prompt=none` / org MFA unsatisfied with `prompt=none` | Redirect to the registered `redirect_uri` with `error`, echoed `state`, and RFC 9207 `iss` |
| `request` parameter present (OIDC Core §6.1 / §3.1.2.6)                                                                                      | Redirect with `error=request_not_supported`, `state`, `iss`; never a `code`                |
| Non-PAR `request_uri` (OIDC Core §6.1 / §3.1.2.6)                                                                                            | Redirect with `error=request_uri_not_supported`, `state`, `iss`; never a `code`            |
| PAR `request_uri` expired, reused or bound to another `client_id` (RFC 9126 §4)                                                              | HTTP 400 `invalid_request` (no open redirect)                                              |
| PAR push with bad client auth / invalid authorization parameters (RFC 9126 §2.3)                                                             | JSON OAuth error (`invalid_client`, `invalid_request`, `invalid_scope`, …)                 |
| `max_age` exceeded (no `prompt=none`) or `prompt=login`                                                                                      | Redirect to Signaculum `/login` (then back to authorize)                                   |
| Unknown, revoked or unregistered `redirect_uri`                                                                                              | HTTP 401 (no redirect to an attacker URI)                                                  |
| Bad token request (verifier, client secret, …)                                                                                               | JSON OAuth error (`invalid_grant`, `invalid_request`, `invalid_client`, …)                 |
| Revocation with a wrong client secret                                                                                                        | HTTP 401 `invalid_client`                                                                  |
| Userinfo without / with invalid Bearer                                                                                                       | 401 `invalid_token` + `WWW-Authenticate`                                                   |
| Userinfo without `openid` scope                                                                                                              | 403 `insufficient_scope`                                                                   |
| Introspection without / with bad client auth                                                                                                 | 401 `invalid_client`                                                                       |
| Introspection missing `token`                                                                                                                | 400 `invalid_request`                                                                      |
| Unregistered `post_logout_redirect_uri`                                                                                                      | HTTP 400                                                                                   |
| Forged / foreign `id_token_hint` while signed in                                                                                             | Confirmation page, then logout of the local session on confirm                             |

Redirect URIs and post-logout redirect URIs match **exactly** (no prefix or wildcard matching).
