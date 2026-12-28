# Admin REST API

Machine-accessible administration under `/api/v1`, authenticated with Bearer API
keys for an installation or an organisation.

OpenAPI 3.1: `GET /api/v1/openapi.json` (hand-written; no generator package).

## Authentication

Keys run on [`qiick/laravel-api-keys`](https://github.com/qiick-io/laravel-api-keys) (`^0.3@beta`,
configured in `config/api-keys.php`): token format, verification order, refusals, rate limits,
rotation and expiry notices are the fleet's, and Signaculum adds its owner rule and lifetime cap.

1. Open **Settings → Account → API keys**. Admins can filter by Installation or Organisation; pick an organisation when issuing a tenant key.
   The issuing human membership owns the key, and the credential ceiling follows that
   membership's live grants. A super-admin can issue an installation key (leave Organisation empty / Installation filter), owned by the
   singleton `instance_service` principal. The issuer must retain live instance access, and the
   installation ceiling and the key's scopes govern each request. The token is shown once.
2. Send `Authorization: Bearer sig_live_…` (`sig_test_…` outside production). A tenant key
   always acts in its own organisation, on every route. `X-Organisation-Id` is no longer needed;
   a request that sends it with another organisation is refused.
3. The token is `sig_<live|test>_<id><secret><checksum>`: the public part `sig_<env>_<id>`
   (8-character id) is what the UI, the activity log and support threads show; the 32-character
   secret is never stored, and a 6-character checksum lets scanners drop typos (token version 2).
   Only the SHA-256 of the full token is kept. Secret scanners match
   `\bsig_(?:live|test)_[A-Za-z0-9]{40}(?:[A-Za-z0-9]{6})?\b`.
4. A key that cannot authenticate is `401` with `WWW-Authenticate: Bearer error="invalid_token"`
   and `{"message": "…", "error": "invalid_token"}`: missing, unknown, expired or revoked key, a key
   whose owner or live credential binding is unavailable, or a request with the wrong organisation.
   A request from outside the key's IP allowlist gets the same generic `401` and counts toward
   the failed-attempt limit, just like an unknown key or wrong secret.
   A tenant key loses access when its owner loses the relevant membership or grants. An installation
   key follows its service principal and stops authenticating as soon as its issuer loses instance access.
5. A missing scope is `403` with `"error": "insufficient_scope"` and the `scope` it needed; a key
   whose stored scopes no longer parse is `403 insufficient_scope` too ("The API key holds no
   scopes."). The per-key rate limit is `429` (`too_many_requests`, with `Retry-After` and
   `X-RateLimit-*`), and so is
   more than `API_ADDRESS_RATE_LIMIT_PER_MINUTE` (60) requests from one address in a minute,
   counted before the key is checked. A non-positive value uses the default of 60 requests per minute.
   `API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE` and `API_KEYS_FAILED_ATTEMPTS_PER_MINUTE` require
   positive values.
   After `API_KEYS_FAILED_ATTEMPTS_PER_MINUTE` (20) failed attempts from one address in a minute,
   every key from that address, the right one included, is `429` until the minute ends.
   The counters use the cache store in `API_KEYS_CACHE_STORE`, or `CACHE_STORE` (`database` by
   default) when it is unset; `php artisan api-keys:check` names the active one. An unreachable
   store answers `503 service_unavailable`, never an open door.
6. **Rotation** issues a new secret for the same key (same prefix, scopes and audit trail). The
   old token keeps working for `api-keys.rotation_grace_hours` (`API_KEYS_ROTATION_GRACE_HOURS`, 24 by default). Revoking ends both.
   Super-admins can manage installation keys. Tenant key owners can manage their own keys while they manage the organisation.
   A rotation sets a new `expires_at` (see 9), so it never extends a key past the maximum.
7. Keys are managed in the signed-in admin UI only: no API key can create, rotate or widen a key,
   and an API key never establishes a web session (it has its own `api-key` guard).
8. Creators get one mail per key and expiry once the key expires within seven days
   (`api-keys:notify-expiring`, scheduled daily; `API_KEYS_EXPIRY_NOTICE_DAYS`) while they are still
   active instance admins; when the creator is not, every active instance admin gets it. A rotation
   sets a new expiry, which gets its own mail.
9. **Every key expires.** `expires_at` is required at creation and at rotation, in the future and
   at most `api.key_max_lifetime_days` (`API_KEY_MAX_LIFETIME_DAYS`, 365 by default) after the
   creation or rotation; the limit itself is allowed. A request without an expiry or past the
   limit is refused with `422` (the console form shows the error); the actions refuse it too.
   The console proposes an expiry 90 days ahead, or the configured maximum if it is lower.
   A maximum outside 1–365 days stops the application at boot. Signaculum converts submitted expiry offsets to UTC before checking and storing them. `api_keys.expires_at` is `NOT NULL`.
10. **When the issuer loses instance access**, their installation keys return `401 invalid_token`
    on the next request. Deactivation and deletion permanently revoke the keys. Reactivating
    the issuer leaves the keys revoked. The other active super-admins get one mail per affected
    key and can review the records under **Settings → Account → API keys**. An active super-admin
    can issue a replacement for any integration that still needs access.

## Scopes

Scopes follow the shared qiick vocabulary `<resource>:<read|write>`. **`write` implies `read`** on
the same resource, so a key stores one scope per resource, the highest it holds. The SQL
perimeter also applies to tenant keys. Tenant keys can list and manage existing users and
memberships in their organisation as permitted by the owner's grants. Creating accounts,
creating organisations through this API and managing installation OAuth clients require an
installation key. Account-wide updates require management access to all of the target's
organisations.

| Scope                 | Access                                              |
| --------------------- | --------------------------------------------------- |
| `users:read`          | List and show users                                 |
| `users:write`         | Create, update, deactivate, reset 2FA               |
| `organisations:read`  | List/show organisations and memberships             |
| `organisations:write` | Create organisations; add/update/remove memberships |
| `applications:read`   | List and show OIDC applications                     |
| `applications:write`  | Create applications; rotate client secret           |

Endpoints are gated by scope route middleware (`EnsureApiKeyScopeMiddleware`), a declared
divergence from the app-ui baseline: the identity provider gates its own resources this way.

## Endpoints (summary)

- `GET/POST /api/v1/users`, `GET/PATCH /api/v1/users/{id}`
  A changed email loses its verification (`email_verified_at` is `null`) and Signaculum mails
  a verification link to the new address. The previous address gets a notice without the new one.
- `POST /api/v1/users/{id}/deactivate`, `POST /api/v1/users/{id}/reset-two-factor`
  The factor reset removes passkeys, authenticator enrollment, and recovery codes,
  revokes database-backed browser sessions and OAuth grants, and notifies the account owner.
- `GET/POST /api/v1/organisations`, `GET /api/v1/organisations/{organisation_id}`
- `GET/POST /api/v1/organisations/{organisation_id}/memberships`
- `PATCH/DELETE /api/v1/organisations/{organisation_id}/memberships/{user_subject}`

The membership endpoints accept the `admin`, `member` and `billing` roles. Grant
the `owner` role in the web console with identity confirmation. The Admin API
returns `403` if a membership request includes `owner`. Changing an existing
owner's membership still requires an owner-issued organisation key or an
installation key with `organisations:write`. Creating an organisation makes its
creator the initial owner.

- `GET/POST /api/v1/applications`, `GET /api/v1/applications/{id}`
- `POST /api/v1/applications/{id}/rotate-secret`

The membership list accepts `page` and `per_page` and returns pagination metadata
and an RFC 8288 `Link` header.

Lists accept `page`, `per_page` (max 100), and where noted `search` / `sort` / `direction`.
`GET /api/v1/applications` accepts `registration_origin` as an exact-match filter for the 64-character lowercase hexadecimal fingerprint returned in application responses. Manually registered applications have a `null` fingerprint.
The paginated lists (users, organisations, applications) also send an RFC 8288 `Link` header
(`first`, `prev`, `next`, `last`) with the same pages as the body's `links`. Its URLs are built on
`APP_URL`, never on the request's host, and keep only the list's own filters and `per_page`.
Responses use snake_case JSON resources. Writes reuse the same `*Action` classes as the UI and appear in the activity log.

## Audit

Every activity entry an Admin API request writes is attributable to the key that authorised it:

- **causer** is the key's owner principal. Installation key events show the `instance_service`
  principal ("Instance Admin API" in **Admin → Activity log**). Tenant key events show the
  issuing membership principal.
- `properties.api_key_id`: the key's public UUID, and `properties.api_key_prefix`: its public
  prefix (`sig_<env>_<id>`, as the console lists it);
- `properties.api_key_created_by`: the public subject UUID of the admin who created the key.

`tests/Feature/Api/AdminApiAuditTest.php` calls every write route of the Admin API and fails when
one writes no entry, or an entry without these fields; a new write route fails it until it is
listed there.

Create payloads are built into the same `*Data` object as the admin UI's form requests —
`ApplicationData::fromValidated()`, `OrganisationData::fromValidated()` — and those refuse to build a
payload whose property they do not carry, so a field added for the UI reaches the API or fails loudly.
`tests/Feature/Api/AdminApiApplicationFieldParityTest.php` walks `ApplicationData`'s properties by
reflection and asserts each one is accepted by the create validation and present in the API resource (#186).
