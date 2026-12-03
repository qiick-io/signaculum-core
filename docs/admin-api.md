# Admin REST API

Machine-accessible administration under `/api/v1`, authenticated with Bearer API
keys managed in **Admin → API keys**. The Inertia UI never calls this API.

OpenAPI 3.1: `GET /api/v1/openapi.json` (hand-written; no generator package).

## Authentication

Keys run on [`qiick/laravel-api-keys`](https://github.com/qiick-io/laravel-api-keys) (`^0.3@beta`,
configured in `config/api-keys.php`): token format, verification order, refusals, rate limits,
rotation and expiry notices are the fleet's, and Signaculum adds its owner rule and lifetime cap.

1. Create a key in **Admin → API keys**. Select a managed organisation to issue a tenant key.
   The issuing human membership owns the key, and the credential ceiling follows that
   membership's live grants. A super-admin can also issue an installation key owned by the
   singleton `instance_service` principal. The installer ceiling and the key's scopes govern
   that credential. The token is shown once.
2. Send `Authorization: Bearer sig_live_…` (`sig_test_…` outside production). For a tenant key,
   also send `X-Organisation-Id` with that organisation's lower-case UUID.
3. The token is `sig_<live|test>_<id><secret><checksum>`: the public part `sig_<env>_<id>`
   (8-character id) is what the UI, the activity log and support threads show; the 32-character
   secret is never stored, and a 6-character checksum lets scanners drop typos (token version 2).
   Only the SHA-256 of the full token is kept. Secret scanners match
   `\bsig_(?:live|test)_[A-Za-z0-9]{40}(?:[A-Za-z0-9]{6})?\b`.
4. A key that cannot authenticate is `401` with `WWW-Authenticate: Bearer error="invalid_token"`
   and `{"message": "…", "error": "invalid_token"}`: missing, unknown, expired or revoked key, a key
   whose owner or live credential binding is unavailable, or a request with the wrong organisation.
   A tenant key loses access when its owner loses the relevant membership or grants. An installation
   key follows its service principal and requires at least one active instance admin (#229).
5. A missing scope is `403` with `"error": "insufficient_scope"` and the `scope` it needed; a key
   whose stored scopes no longer parse is `403 insufficient_scope` too ("The API key holds no
   scopes."); an address outside the key's IP allowlist is `403` (`ip_not_allowed`); the per-key
   rate limit is `429` (`too_many_requests`, with `Retry-After` and `X-RateLimit-*`), and so is
   more than `API_ADDRESS_RATE_LIMIT_PER_MINUTE` (60) requests from one address in a minute,
   counted before the key is checked; `0` switches that address limit off, as
   `API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE=0` switches off the default per-key limit only.
   After `API_KEYS_FAILED_ATTEMPTS_PER_MINUTE` (20) wrong guesses from one address in a minute,
   every key from that address, the right one included, is `429` until the minute ends.
   The counters use Laravel's rate limiter on the default cache store (`database` by default,
   Redis when configured; `php artisan api-keys:check` names the active one). An unreachable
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
   at most `api.key_max_lifetime_days` (`API_KEY_MAX_LIFETIME_DAYS`, 90 by default) after the
   creation or rotation; the limit itself is allowed. A request without an expiry or past the
   limit is refused with `422` (the console form shows the error); the actions refuse it too.
   The variable can only lower the 90-day ceiling: a value above 90 (or below 1) stops the
   application at boot. An expiry sent with a timezone offset is converted to the application
   timezone before it is checked and stored, and `api_keys.expires_at` is `NOT NULL`.
10. **When the creator stops being an instance admin**, every other active instance admin gets
    one mail per Admin API key the creator made that still works: "the key `name` was created
    by `user`, who is no longer an instance admin", with a link to **Admin → API keys** to
    revoke it. The paths differ in what happens to the key:

    | Path                                                                           | Key         | Mail                                        |
    | ------------------------------------------------------------------------------ | ----------- | ------------------------------------------- |
    | Super-admin role revoked (console, `signaculum:make-admin --revoke`)           | stays valid | creator is no longer an instance admin      |
    | Group edit or deletion removes the admin role they held through it             | stays valid | creator is no longer an instance admin      |
    | Account deactivated (console, `POST /api/v1/users/{id}/deactivate`, LDAP sync) | stays valid | creator is no longer an instance admin      |
    | Account deleted                                                                | **revoked** | key revoked because its creator was deleted |

    Deletion revokes on purpose: it is deliberate and irreversible, and a key whose `created_by`
    no longer names a person would weaken the audit trail. Every demotion path raises the domain
    event `InstanceAdminDemotedEvent` once per demotion: a user demoted on one path and then
    deactivated is reported once. A deletion always raises `ApiKeyCreatorDeletedEvent` for the
    working keys it revoked and the admins are told about each of them, even when the creator
    had already been demoted (and told about) earlier. Keys that had already expired are
    revoked too, without a mail: no integration loses access.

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
| `organizations:read`  | List/show organisations and memberships             |
| `organizations:write` | Create organisations; add/update/remove memberships |
| `applications:read`   | List and show OIDC applications                     |
| `applications:write`  | Create applications; rotate client secret           |

Endpoints are gated by scope route middleware (`EnsureApiKeyScopeMiddleware`), a declared
divergence from the app-ui baseline: the identity provider gates its own resources this way.

## Endpoints (summary)

- `GET/POST /api/v1/users`, `GET/PATCH /api/v1/users/{id}`
- `POST /api/v1/users/{id}/deactivate`, `POST /api/v1/users/{id}/reset-two-factor`
- `GET/POST /api/v1/organizations`, `GET /api/v1/organizations/{slug}`
- `GET/POST /api/v1/organizations/{slug}/memberships`
- `PATCH/DELETE /api/v1/organizations/{slug}/memberships/{user_subject}`
- `GET/POST /api/v1/applications`, `GET /api/v1/applications/{id}`
- `POST /api/v1/applications/{id}/rotate-secret`

Lists accept `page`, `per_page` (max 100), and where noted `search` / `sort` / `direction`.
Responses use snake_case JSON resources. Writes reuse the same `*Action` classes as the UI and appear in the activity log.

## Audit

Every activity entry an Admin API request writes is attributable to the key that authorised it:

- **causer** is the key's owner principal. Installation key events show the `instance_service`
  principal ("Instance Admin API" in **Admin → Activity log**). Tenant key events show the
  issuing membership principal.
- `properties.api_key_id`: the key's public UUID, and `properties.api_key_prefix`: its public
  prefix (`sig_<env>_<id>`, as the console lists it);
- `properties.api_key_created_by`: the id of the admin who created the key.

`tests/Feature/Api/AdminApiAuditTest.php` calls every write route of the Admin API and fails when
one writes no entry, or an entry without these fields; a new write route fails it until it is
listed there.

Create payloads are built into the same `*Data` object as the admin UI's form requests —
`ApplicationData::fromValidated()`, `OrganizationData::fromValidated()` — and those refuse to build a
payload whose property they do not carry, so a field added for the UI reaches the API or fails loudly.
`tests/Feature/Api/AdminApiApplicationFieldParityTest.php` walks `ApplicationData`'s properties by
reflection and asserts each one is accepted by the create validation and present in the API resource (#186).
