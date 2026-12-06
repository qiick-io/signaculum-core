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

`signaculum:upgrade` migrates (unless `--no-migrate`), syncs permissions, runs `outbound:check` (webhook config, schedule, and the tables' columns: a schema from an older beta fails it and stops the upgrade; recreate the database with `php artisan migrate:fresh --seed`), runs `access:check`, runs any version-specific data steps, runs `api-keys:check`, clears runtime caches and restarts the queue. It does **not** run Composer or npm.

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

`1.0.0-beta.2` replaces several tables with those of the fleet packages (`qiick/laravel-access`: groups and `principals`; `qiick/laravel-api-keys`: `api_keys`) by editing their `create_` migrations, as allowed before the first stable release. A beta.1 database cannot be migrated forward: `signaculum:upgrade` or `RUN_MIGRATIONS=true` would run the new `create_` migrations against tables that already exist and stop. Production refuses `migrate:fresh`, so the cutover recreates the database instead. Nothing in it is carried over.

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
