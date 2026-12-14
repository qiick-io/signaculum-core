# Upgrade

How to move an existing Signaculum install to a newer release. **Do not** run `composer create-project` again — that only copies a fresh tree once.

Existing accounts keep setup closed. Initialize a newly provisioned empty instance using [First run](./install.md#first-run).

## Steps

1. Put the new code in place (git merge / checkout of a release tag, image pull, or `signaculum:upgrade --sync-upstream=vX.Y.Z`).
2. Install dependencies and rebuild the frontend:

    ```bash
    composer install --no-dev --optimize-autoloader
    npm ci
    npm run build
    ```

3. Run the upgrade command:

    ```bash
    php artisan signaculum:upgrade
    ```

    In production:

    ```bash
    php artisan signaculum:upgrade --force
    ```

`signaculum:upgrade` migrates (unless `--no-migrate`), syncs permissions, runs the outbound, access, audit, settings and API key checks, runs the data upgrade steps, clears runtime caches and restarts the queue. It does **not** run Composer or npm.

The upgrade never trusts a configuration cache left by an earlier build: it clears one first, re-checks before migrating, and resolves the target from CLI `--env` or process `APP_ENV` only — never from a cached environment name. It **does not** rebuild `config:cache` (or route/event/view caches); the deploy pipeline owns that step and must use the same process `APP_ENV` for build, caching and runtime. If Artisan cannot boot on a stale cache, delete it with `php scripts/clear-config-cache.php` and retry. See the [deploy runbook](./runbooks/deploy.md) for the full order and rollback steps.

### Opt-in upstream sync

If your tree is a git clone of your own remote and you want to pull official release files:

```bash
php artisan signaculum:upgrade --sync-upstream=v1.0.0-beta.1 --dry-run
php artisan signaculum:upgrade --sync-upstream=v1.0.0-beta.1 --yes
```

`--sync-upstream` may overwrite local files. Use `--dry-run` first. A dirty working tree needs `--force`.

## Docker

Pull (or rebuild) the image for the new tag, keep the same volumes for `database/` and `storage/`, then run migrations / upgrade inside the container:

```bash
docker compose pull   # when using GHCR tags
docker compose up -d
docker compose exec signaculum php artisan signaculum:upgrade --force --no-migrate
# or let RUN_MIGRATIONS=true on boot, then clear caches:
docker compose exec signaculum php artisan optimize:clear
```

Preserve `storage/oauth-*.key` and the database (including the `signing_keys` table). See [Key rotation and backup](./key-rotation-and-backup.md).

## Upgrade notes

Every released version lists **Upgrade notes** under its heading in [CHANGELOG.md](../CHANGELOG.md). Read them before you upgrade.

### qiick package release candidates

The current `develop` schema upgrades in place. The migration widens webhook signing columns while retaining existing endpoints and delivery history. Audit and settings already have the required columns and indexes on this baseline. Back up the database, stop HTTP traffic, workers and the scheduler, and keep the old `APP_KEY` and any `APP_PREVIOUS_KEYS` available. Verify the backup before proceeding.

1. On the old build, run `php artisan audit:verify --json` and save its result with the backup. If it reports a break, or the database contains beta audit erasure proofs, preserve the ledger and resolve the evidence transition before proceeding. The RC can verify neither UUID-only beta erasure proofs nor mixed SHA-256 and HMAC seals.
2. Resolve legacy webhook receivers and raw secrets before upgrading. Rotate the legacy secret to a `whsec_` key, drain pending legacy deliveries and migrate the receiver to Standard Webhooks. The migration refuses databases with a legacy raw secret flag. Set API key quotas `API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE` and `API_KEYS_FAILED_ATTEMPTS_PER_MINUTE` to positive values or leave them unset.
3. Remove the retired variables listed below, except the MCP OAuth and CIMD switches that carry an opt-out. Clear any old configuration cache with `php scripts/clear-config-cache.php`. Install dependencies and build, then run `php artisan signaculum:upgrade --force` before rebuilding Laravel caches or restarting traffic. With Docker, run the command in a one-off service container with its entrypoint overridden to `php`, passing `artisan signaculum:upgrade --force` as arguments.
4. The command records the verified old heads and count in a single `audit / legacy_chain_checkpoint` entry, clears only the old seal fields, then seals eligible retained rows with HMAC. The checkpoint joins the keyed chain after the normal five-minute seal delay. It checks and re-encrypts settings to the v3 envelope and re-encrypts any legacy outbound ciphertext. Rerunning the command leaves the existing checkpoint in place. Before resuming workers, remove the remaining MCP environment variables, rebuild caches if used and verify the audit again.

After re-encrypting settings or re-sealing audit rows, rollback to the old code requires the pre-upgrade database backup and its matching key configuration. Record the cutover time with that backup so any writes made after the cutover can be accounted for before a restore.

#### Laravel Cloud variables to remove

Remove the same keys from self-hosted environments and from published configuration that still reads them. Clear any build-time or runtime cache carrying the old keys.

| Area              | Variables                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                           |
| ----------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| MCP OAuth         | `MCP_OAUTH_ENABLED`, `MCP_OAUTH_CIMD_ENABLED`, `MCP_OAUTH_MIGRATIONS_CLIENT_ORGANISATION_TRIGGER`, `MCP_OAUTH_COMPANION_ENABLED`, `MCP_OAUTH_REVOCATION_ENABLED`. The upgrade saves off, empty and invalid values of the first two as disabled Settings values. Keep those two variables in the upgrade environment until the command succeeds, then remove them. Composer discovery can run during this window. Ordinary boots reject the first three while present. Rename an older `MCP_OAUTH_LOAD_MIGRATIONS` to `MCP_OAUTH_MIGRATIONS_LOAD` only in applications that run the MCP OAuth provider.                                                                                                                                                                              |
| Outbound webhooks | `OUTBOUND_WEBHOOK_AUTO_DISABLE`, `OUTBOUND_WEBHOOK_AUTO_DISABLE_NO_SUCCESS_DAYS`, `OUTBOUND_WEBHOOK_AUTO_DISABLE_MIN_CONSECUTIVE_FAILURES`, `OUTBOUND_WEBHOOK_AUTO_DISABLE_NOTIFY_OWNER`, `OUTBOUND_WEBHOOK_RESPECT_RETRY_AFTER`, `OUTBOUND_WEBHOOK_RETRY_PRESET`, `OUTBOUND_WEBHOOK_RETRY_JITTER`, `OUTBOUND_WEBHOOK_TIMEOUT_SECONDS`, `OUTBOUND_WEBHOOK_DEFAULT_MAX_CONCURRENCY`, `OUTBOUND_WEBHOOK_ALLOW_RAW_LEGACY_SECRET`, `OUTBOUND_MAX_REDIRECTS`. Use product or endpoint configuration where a documented override is supported.                                                                                                                                                                                                                                           |
| HTTP basics       | `HTTP_BASICS_SECURITY_ENABLED`, `HTTP_BASICS_X_FRAME_OPTIONS`, `HTTP_BASICS_REFERRER_POLICY`, `HTTP_BASICS_PERMISSIONS_POLICY`, `HTTP_BASICS_CSP_MODE`, `HTTP_BASICS_CSP`, `HTTP_BASICS_CSP_REPORT_ONLY`, `HTTP_BASICS_CSP_REPORT_URI`, `HTTP_BASICS_CSP_PROFILE`, `HTTP_BASICS_CSP_NONCE`, `HTTP_BASICS_HSTS_MAX_AGE_SECONDS`, `HTTP_BASICS_HSTS_SUBDOMAINS`, `HTTP_BASICS_HSTS_PRELOAD`, `HTTP_BASICS_BASELINE_ON_API_ROUTES`, `HTTP_BASICS_REQUEST_ID_ACCEPT_FROM`, `HTTP_BASICS_TRUST_WILDCARD_PROXIES`, `HTTP_BASICS_ERROR_FORMAT`, `HTTP_BASICS_PROBLEM_TYPE_BASE_URI`, `HTTP_BASICS_IDEMPOTENCY_KEY_FORMAT`, `HTTP_BASICS_IDEMPOTENCY_REPLAY_HEADER`, `HTTP_BASICS_IDEMPOTENCY_ANON_ENABLED`, `HTTP_BASICS_IDEMPOTENCY_ANON_COMPONENTS`, `HTTP_BASICS_IDEMPOTENCY_DOCS_URL`. |
| Signaculum        | `SECURITY_HEADERS_ENABLED`, `SECURITY_X_FRAME_OPTIONS`, `SECURITY_REFERRER_POLICY`, `SECURITY_PERMISSIONS_POLICY`, `SECURITY_CSP`. Configure browser headers in `config/security.php` and HSTS on the reverse proxy.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                |
| Access            | `ACCESS_USE_PACKAGE_GATE`, `ACCESS_GATE_SHADOW`, `ACCESS_GATE_SHADOW_LOG_CHANNEL`.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                  |

Signaculum installs the MCP OAuth library with its provider discovery disabled because Signaculum owns the Passport routes. There is no MCP OAuth runtime or event consumer on this baseline. The relying-party OIDC client package is separate from Signaculum's provider.

### Earlier beta releases

For `1.0.0-beta.1` (first tagged release):

- Fresh installs: `create-project` then `signaculum:install` (migrate is no longer part of `create-project`).
- Trees installed from earlier `develop` snapshots: put this tag's code in place, `composer install`, then `signaculum:upgrade` so migrations apply (`activity_log`, `email_login_codes`, `organisations.is_mfa_required`, `webhooks` / `webhook_deliveries`, `api_keys`, and earlier OIDC / org tables).
- New dependency: `spatie/laravel-activitylog`.
- Authentication & security settings replace the old `weak` / `medium` / `strong` password presets with granular fields. Re-save that page after upgrade if you relied on a stored preset; enable “Reject breached passwords” explicitly if you want the HIBP check (it is never implied).
- Email-code login and outbound webhooks need a **queue worker**. Mail (verification, reset, invitations, email codes) and webhook delivery are queued.
- Admin REST API keys are created under Settings → Account → API keys after upgrade; there is no seed key.

## Pre-RC database reset

The pre-RC build edits migrations that shipped in `v1.0.0-beta.1` and replaces the product activity log and settings migrations with the fleet packages' versions. Existing beta databases require a reset. Use the cutover procedure below with the pre-RC code and an empty database. Preserve the old database and configuration as a backup. Users, audit history, settings and other records from the old database stay in that backup and must be recreated where needed.

Keep `APP_KEY` and the Passport keys. Set independent `OIDC_TOKEN_ENCRYPTION_KEY` and `PASSKEYS_USER_HANDLE_SECRET` values with at least 32 bytes each. Run `php artisan signaculum:check` before serving traffic. Re-register applications, webhooks and administrators after initializing the new database.

### Breaking Admin API change for beta clients

Update organisation detail and membership requests from `/api/v1/organizations/{slug}` to `/api/v1/organizations/{organisation_id}`. Get the immutable UUID from the `id` returned by `GET /api/v1/organizations` or `POST /api/v1/organizations`. Use that UUID for the organisation path parameter and keep the existing `/memberships` and `/{user_subject}` suffixes. A slug in the organisation path returns 404.

## Beta database cutover (`1.0.0-beta.2`)

`1.0.0-beta.2` replaces several tables with those of the fleet packages (`qiick/laravel-access`: groups and `principals`; `qiick/laravel-api-keys`: `api_keys`) and folds database indexes and constraints into the `create_` migrations. Recreate databases built from beta.1 or an earlier development snapshot to apply the complete schema. Production refuses `migrate:fresh`, so follow the cutover below and keep the old database as a backup.

**What is lost and what to keep**

- Lost with the database: users and their passkeys and two-factor enrolments, organisations, groups, OIDC applications (client ids and secrets), consents and tokens, Admin API keys, webhooks, settings, the activity log, and the `id_token` signing keys (`signing_keys`).
- Keep: `APP_KEY` and `storage/oauth-*.key` (Passport), and your `.env`. Relying parties must be registered again and given their new client credentials; they fetch the new signing key from `/.well-known/jwks.json` (one with a cached JWKS fails until it refreshes). Admin API keys and webhook endpoints are issued again.

**Steps**

1. Back up the beta.1 database (and `storage/`), then stop the app and its queue worker.
2. Recreate an empty database:
    - SQLite: move `database/database.sqlite` aside and create an empty file (`touch database/database.sqlite`).
    - PostgreSQL / MySQL: drop the database and create it again, empty, with the same name and owner.
    - Docker: stop the stack and remove the volume that holds `database/` (for SQLite) or recreate the database on the server; keep the `storage/` volume.
3. Put the beta.2 code in place and install dependencies, as in the steps above.
4. Build the empty schema and sync permissions:

    ```bash
    php artisan migrate --force
    php artisan signaculum:sync-permissions
    php artisan signaculum:rotate-signing-key
    php artisan optimize:clear
    ```

    With Docker, `RUN_MIGRATIONS=true` runs the first two on boot. Run the remaining commands with `docker compose exec signaculum php artisan …`.

5. Start the app and the queue worker. Follow [First run](./install.md#first-run) to create the owner in the browser, then register the applications, organisations, API keys and webhooks again.

## After upgrade

- Run `php artisan signaculum:check` and confirm `GET /health/ready` returns 200.
- Confirm a queue worker is running if you use mail or webhooks.
- Spot-check discovery (`/.well-known/openid-configuration`) and a test login from a registered client.
- If you rotated signing keys as part of maintenance, leave the overlap window in place — [Key rotation and backup](./key-rotation-and-backup.md).
