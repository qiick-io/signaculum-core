# OIDC clients (applications)

Instance admins register relying parties under **Admin → Applications**. Each application is an OAuth 2.0 / OpenID Connect client. The living wire contract is [OIDC profile](./oidc-profile.md).

## Register a client

In the Applications drawer set:

| Field                         | Meaning                                                                                                                                                 |
| ----------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Name**                      | Shown on the consent screen.                                                                                                                            |
| **Redirect URIs**             | One per line. Exact match at runtime (no wildcards). `https` required except localhost. No fragments.                                                   |
| **Post-logout redirect URIs** | Exact match for RP-initiated logout (`post_logout_redirect_uri`).                                                                                       |
| **Back-channel logout URI**   | Absolute HTTPS URL that accepts form-encoded `POST` with `logout_token` (optional). The server checks the destination and never follows redirects.      |
| **Back-channel session**      | Records that the client requires the `sid` claim in logout tokens.                                                                                      |     |
| **Front-channel logout URI**  | Absolute https URL loaded in a hidden iframe on logout (optional; OIDC Front-Channel Logout 1.0). Exact value; no fragment.                             |
| **Front-channel session**     | Enabled by default for new applications. Signaculum appends `iss` and `sid` to the front-channel logout URI. Both are required by `qiick/laravel-oidc`. |
| **Confidential / public**     | Confidential clients have a secret; public clients use PKCE only (`token_endpoint_auth_methods_supported` includes `none`).                             |
| **First-party**               | Skips the consent screen for this instance's own apps.                                                                                                  |
| **Allow client credentials**  | Opt-in for confidential clients only: machine tokens without a user (`grant_type=client_credentials`). No `id_token`, no refresh token.                 |

For back-channel logout use HTTPS on port 443. You can omit the port or write `:443` explicitly.

On create, Signaculum shows the **client id** and **client secret** once. Store the secret offline; regenerate from the UI if it is lost (confirm dialog). Delete requires typed confirmation.

The drawer also shows the discovery URL and a ready-to-run `oidc:configure` example for [`qiick/laravel-oidc`](https://github.com/qiick-io/laravel-oidc).

## Dynamic client registration

An operator can enable RFC 7591 registration with `OIDC_DYNAMIC_CLIENT_REGISTRATION_ENABLED=true`. Generate a random initial access token with at least 256 bits of entropy. Give the token only to clients authorized to register, and set `OIDC_INITIAL_ACCESS_TOKEN_SHA256` to the lowercase SHA-256 digest of the exact token bytes. Rebuild cached configuration and routes after changing these settings.

Authorized clients send the initial token as `Authorization: Bearer …` to the `registration_endpoint` from discovery. Successful and failed requests share a limit of ten requests per minute per address. Lifetime registrations are unrestricted. The response includes a new client ID and, for confidential applications, the client secret. Store the secret before closing the response. See the [registration profile](oidc-profile.md#dynamic-client-registration) for the available metadata.

For incident response, open **Admin → Applications → Filters → Registration origin**. The credential currently configured is labelled **Current initial access token**. Record its origin fingerprint from an application before rotating the credential. After rotation, select the same origin and revoke the affected applications. The Admin API includes the fingerprint as `registration_origin` and accepts that field as an exact-match list filter. If you retained only the former token digest, recover its fingerprint locally by taking the lowercase SHA-256 of `signaculum-dcr:` followed by that digest. Consent identifies automatically registered clients and shows their redirect host.

## Protocol expectations

- **Authorization code + PKCE S256** for interactive SSO (required for every client, including confidential).
- **`nonce`** required on every `openid` authorize request. Send at most 255 bytes. Signaculum echoes it in the `id_token`.
- **`state`** is passed through; clients must validate it.
- Scopes: `openid`, `profile`, `email`, `qiick.orgs` (organisations — see [Organisations](./organisations.md)).
- Logout: register post-logout, back-channel and optional front-channel URIs; Signaculum supports RP-initiated, back-channel and front-channel logout.

## Connect a Laravel app (`qiick/laravel-oidc`)

On the application:

```bash
composer require 'qiick/laravel-oidc:^1.0@rc' 'qiick/laravel-outbound:^1.0@rc'
php artisan vendor:publish --tag=oidc-config
php artisan migrate
php artisan oidc:configure \
  --issuer=https://signaculum.example.com \
  --client-id=... \
  --client-secret=...
```

`oidc:configure` checks discovery (issuer, code flow, PKCE S256), JWKS, client type and redirect URIs, and prints the redirect, post-logout and back-channel URIs to register in Signaculum. `--write-env` writes `OIDC_*` only when every check passed. Add scope `qiick.orgs` in the app's `oidc.scopes` when you need the `orgs` claim.

Typical URIs for the package defaults:

| Purpose      | URI                                                                                                                           |
| ------------ | ----------------------------------------------------------------------------------------------------------------------------- |
| Redirect     | `{APP_URL}/auth/oidc/callback`                                                                                                |
| Post-logout  | `{APP_URL}/auth/oidc/logged-out` from the next laravel-oidc beta; `{APP_URL}/` before it (or `oidc.post_logout_redirect_uri`) |
| Back-channel | `{APP_URL}/auth/oidc/backchannel-logout`                                                                                      |

While an application moves to the next laravel-oidc beta, register both post-logout URIs: Signaculum matches the `post_logout_redirect_uri` exactly against the registered list.

## Machine clients

Prefer authorization code for people. Use **client credentials** only when no human is present (jobs, agents). Enable “Allow client credentials” on a confidential application. Introspection (`POST /oauth/introspect`) and revocation (`POST /oauth/revoke`) are available to confidential clients — see [OIDC profile](./oidc-profile.md).
