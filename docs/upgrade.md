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

`signaculum:upgrade` migrates (unless `--no-migrate`), syncs permissions, runs the outbound, access, audit, settings, API key and upstream OIDC checks, runs the data upgrade steps, clears runtime caches and restarts the queue. It does **not** run Composer or npm. A second upgrade started while the first is still running waits a few seconds, then exits with `Another signaculum:upgrade is already running`.

The upgrade never trusts a configuration cache left by an earlier build: it clears one first, re-checks before migrating, and resolves the target from CLI `--env` or process `APP_ENV` only — never from a cached environment name. It **does not** rebuild `config:cache` (or route/event/view caches); the deploy pipeline owns that step and must use the same process `APP_ENV` for build, caching and runtime. If Artisan cannot boot on a stale cache, delete it with `php scripts/clear-config-cache.php` and retry. See the [deploy runbook](./runbooks/deploy.md) for the full order and rollback steps.

### Opt-in upstream sync

If your tree is a git clone of your own remote and you want to pull official release files:

```bash
php artisan signaculum:upgrade --sync-upstream=vX.Y.Z --dry-run
php artisan signaculum:upgrade --sync-upstream=vX.Y.Z --yes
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

### Activity log retention settings

**Databases built from an earlier `develop` snapshot need a reset:** `create_users_table` has the new `users.email_assigned_at` column, and `create_organisation_invitations_table` has `public_id` and `accepted_by_user_id`. Saving an account or an invitation fails without them. Run `php artisan migrate:fresh --seed` locally, or follow the [beta database cutover](#beta-database-cutover-100-beta2) to keep a backup. The new `held_activity_erasures` table comes with its own migration. With the default `CACHE_STORE=database` there is no other manual step.

- **Cache store.** The purge now requires a cache store with shared locks: `database` or `redis`, with the same backend and `CACHE_PREFIX` on every server. With `array`, `null` or a `failover` store that contains one of them, `audit:check` fails and stops `signaculum:upgrade`.
- **More entries are kept.** The saved maximum age stays. The purge now also keeps the newest 10,000 entries of each log past that age. To delete by age only, as before, set **Latest entries kept per log** to 0 in **Settings → General**.
- **Deploy away from 03:00 UTC.** The previous version schedules the purge under a different lock name, so an old and a new scheduler that both run at 03:00 UTC would each start one. Do not deploy between 02:50 and 03:10 UTC, or stop the old scheduler before the new one starts.
- **Bounded runs.** One run processes at most 20,000 entries, counting those it deletes and those it reads to remove visitor details, and stops when it is blocked or takes too long. Removing the invited email from old invitations has its own budget of the same size. A larger backlog takes several days, or several runs of `php artisan audit:prune`.
- **External cron.** Replace `activitylog:clean --days=… --force` with `audit:prune`. Both now apply the saved settings.
- **Failed sign-ins** store a keyed hash instead of the typed email. The JSON and CSV exports of the activity log have the hash in `identifier_hash`. The personal data export lists only the times of failed sign-ins. Older entries keep the typed email until they are purged or the account is erased.
- **Old entries lose personal details for good.** The purge removes the IP address, user agent and sign-in identifier from the entries of every log that **Latest entries kept per log** keeps past 730 days or the maximum age, whichever is longer, and the invited email from invitation entries. Entries under a legal hold are not touched. To keep the IP address, user agent and sign-in identifier, set `AUDIT_KEEP_VISITOR_DETAILS=true` in the environment before you upgrade (with Docker, in the `.env` of the Compose file).
- **Legal holds.** When a hold ends, a daily task now erases the entries of accounts deleted from this version on. Accounts deleted earlier are not covered: their held entries stay until the purge.
- **Rollback.** Deploy the previous version. It ignores the new settings and deletes by age only. Details that a purge has removed do not come back: they need the database backup taken before that purge. Accounts deleted while it runs keep their entries under a legal hold until the purge.

See [Activity log](./activity-log.md).

### OIDC assurance and front-channel logout

Email-code sign-in now has single-factor assurance. Existing email-only sessions and pending codes use the `pwd` fallback at the next token issuance. A completed Fortify TOTP or recovery-code challenge still supplies `otp`. If an organisation requires MFA, users with single-factor sessions will be asked to sign in again using a user-verified passkey or a password with Fortify's challenge.

New client registrations include `iss` and `sid` in front-channel logout by default. Existing applications keep their stored choice. For existing `qiick/laravel-oidc` applications with a front-channel logout URI, enable **Front-channel session** if it is currently off.

### Identity confirmation and browser security

Run `php artisan signaculum:upgrade --force` when deploying this update to install
the Laravel Access identity-confirmation table. Use a server-side session driver
and align any custom CSP with the application’s per-request script nonce.
See the [browser trust boundary](browser-trust-boundary.md) for what the controls protect.

A forced two-factor enable (`force=true`) for an account with a confirmed authenticator app no longer replaces the seed in place. It starts a [replacement](two-factor-setup.md#replace-an-authenticator-app) that takes effect only after the new app's code is verified, then signs out the account's other browsers and revokes its OIDC tokens, as a password change does. Integrations that relied on the immediate swap must call the confirmation endpoint with a code from the new app.

### qiick package release candidates

The current `develop` schema upgrades in place. The migration widens webhook signing columns while retaining existing endpoints and delivery history. Audit and settings already have the required columns and indexes on this baseline. Back up the database, stop HTTP traffic, workers and the scheduler, and keep the old `APP_KEY` and any `APP_PREVIOUS_KEYS` available. Verify the backup before proceeding.

1. On the old build, run `php artisan audit:verify --json` and save its result with the backup. An audit log sealed with a beta of `qiick/laravel-audit` (seals that start with `sha256:`) cannot be upgraded: `signaculum:upgrade` stops at `audit:check`. Start from a new database.
2. Resolve legacy webhook receivers and raw secrets before upgrading. Rotate the legacy secret to a `whsec_` key, drain pending legacy deliveries and migrate the receiver to Standard Webhooks. The migration refuses databases with a legacy raw secret flag. Set API key quotas `API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE` and `API_KEYS_FAILED_ATTEMPTS_PER_MINUTE` to positive values or leave them unset.
3. Remove the retired variables in the [Laravel Cloud checklist](./runbooks/deploy.md#laravel-cloud-variables-to-remove), except the MCP OAuth and CIMD switches that carry an opt-out. Clear any old configuration cache with `php scripts/clear-config-cache.php`. Install dependencies and build, then run `php artisan signaculum:upgrade --force` before rebuilding Laravel caches or restarting traffic. With Docker, run the command in a one-off service container with its entrypoint overridden to `php`, passing `artisan signaculum:upgrade --force` as arguments.
4. The command seals eligible rows with HMAC and checks and re-encrypts settings to the v3 envelope. Follow the [Outbound cutover procedure](../UPGRADING.md#26-december-release-candidates) for existing webhook ciphertext. Before resuming workers, remove the remaining MCP environment variables, rebuild caches if used and verify the audit again.

After re-encrypting settings, rollback to the old code requires the pre-upgrade database backup and its matching key configuration. Record the cutover time with that backup so any writes made after the cutover can be accounted for before a restore.

From `1.0.0-rc.1` packages, run `composer install` and `php artisan signaculum:upgrade --force`; the release candidates up to the 22 December ones add no schema change for Signaculum. The 24, 25, 26 and 27 December releases below add tables and columns. Of the audit releases, rc.15 and rc.16 add no schema change over rc.14. Guzzle must be 7.19.1 or 8.8.1 or later.

#### 27 December release candidates

These releases fix GHSA-7rvv-w5rp-w6m2 (Access 1.0.0-rc.10), GHSA-h4cv-jrq6-fh72 (MCP OAuth 1.0.0-rc.11), GHSA-m74w-v24f-9vjr (Outbound 1.0.0-rc.7) and GHSA-c6mc-4387-6jgj (Audit 1.0.0-rc.14, taken as 1.0.0-rc.16).

1. **Allow `proc_open`.** Outbound resolves webhook hosts in a short-lived PHP CLI process so that a DNS lookup has a time limit. Remove `proc_open` from `disable_functions` for the web, queue worker and scheduler processes, and keep a supported `php` on their `PATH`. The Docker image already allows it.
2. Back up the database, including the audit tables, and keep the audit signing keys (`AUDIT_CHAIN_KEY` and `AUDIT_CHAIN_PREVIOUS_KEYS`) available. Pause delivery and audit maintenance: stop the queue workers and the scheduler, which runs `outbound:work-deliveries`, the audit seal and the activity log purge. Then deploy and run `php artisan signaculum:upgrade --force`. Audit adds `activity_log.retention_digest` and the table `audit_chain_evidence`, and signs the retention state of every sealed entry. The upgrade then runs `audit:check`, `audit:seal` and `audit:verify`. Outbound adds the table `webhook_encryption_conversions`. On an installation that finished the 26 December cutover it records the conversion as complete, and webhook ciphertext stays as it is. After that record exists, values in a legacy format are refused for good. If you are still on Outbound 1.0.0-rc.5 or earlier, first complete the [one-time Outbound cutover](../UPGRADING.md#26-december-release-candidates) and its dry run, instead of the command above, before you restart anything.
3. If the upgrade lists historical gaps that await review, it has still completed. Follow [Historical audit gaps](#historical-audit-gaps) below. If it reports a broken audit chain instead, it stops. Investigate the break before you restart anything.
4. Restart the queue workers and the scheduler once the upgrade passes.

What else changes:

- **Webhook timeouts.** Every webhook POST now times out after at most 15 seconds, including endpoints that stored a longer timeout. Signaculum fixes this cap in `config/outbound.php` (`outbound.webhooks.timeout_seconds`). It does not read `OUTBOUND_WEBHOOK_TIMEOUT_SECONDS`, which is a [retired variable](./runbooks/deploy.md#laravel-cloud-variables-to-remove).
- **Identity confirmation.** More than 60 confirmation attempts per account in one minute get `429 Too Many Requests`.
- **Audit chain breaks.** If `audit:verify` reports a break in an existing chain, compare it with a protected backup or export. Once you have preserved and reviewed the damaged entries, a trusted maintenance process can record the review with `Audit::acknowledgeHistoricalBreak($organisationId, $position, $reason, $reviewer)`, as the [Audit upgrade guide](https://github.com/qiick-io/laravel-audit/blob/v1.0.0-rc.17/UPGRADING.md#from-100-rc16-to-100-rc17) describes. A break stops sealing of its chain until it is acknowledged.
- **Interrupted audit migration.** If the upgrade stops after the evidence backfill has committed, run `php artisan signaculum:upgrade --force` again. The migration then checks the existing evidence the same way `audit:verify` does and completes without changes. The signed historical gaps and breaks that the backfill recorded are allowed there. The ordinary `audit:verify` that the upgrade runs next still reports them until you acknowledge them. The upgrade completes and prints the review step for gaps (see [Historical audit gaps](#historical-audit-gaps)). An unacknowledged break stops `signaculum:upgrade` after the migration has completed. In both cases the retry succeeded: the findings come from the existing chain and are not a failed migration. If it stops with “Audit chain evidence is already initialised but does not verify against the activity rows”, run `php artisan audit:verify --json` and investigate before you migrate again.
- **Activity log purge.** A chain that fails verification or awaits a review keeps its rows. The purge still cleans the healthy chains, then reports the run as failed on Settings → General and in the application log. `audit:prune` and `activitylog:clean` exit `1` in that case.
- **Legal holds.** Signaculum does not set legal holds. A hold written straight to `activity_log.retain_until` of a sealed entry no longer matches its signature, so set holds with `Audit::placeLegalHold()`.
- **MCP OAuth.** Signaculum does not run the MCP OAuth provider, so there are no MCP redirect host blocks to apply again.

##### Historical audit gaps

An installation that purged activity on an audit release before 1.0.0-rc.14 has gaps in its chains without retention receipts. The migration records them, and `php artisan audit:verify --json` lists them under `reviews`, apart from `breaks`. It exits `1` until they are reviewed. `signaculum:upgrade` completes in that case and lists each chain and range, together with the package's warnings. When the configuration was cached, the upgrade runs in a silent worker, and the command then reads the report again in a fresh process to show the same list. That process reads the configuration files, like the worker, even if a configuration cache exists again. The upgrade counts the report only when it matches the exit code: no findings with exit `0`, findings with exit `1`. A break in that report fails the upgrade. So does a missing report, for example after a crash, a signal or a timeout of 30 minutes: then run `php artisan audit:verify` yourself before you restart the workers. Until the review, the daily purge skips those chains and reports its run as failed.

1. List the gaps with `php artisan audit:verify --json`. Each entry under `reviews` names the chain (`instance` or an organisation ID) and its `first_position` and `last_position`.
2. Compare each range with the backup or export taken before the upgrade, or with the purge records of the earlier release, and confirm that only the retention purge removed those entries.
3. Record one acknowledgement per chain with a reason and a stored reviewer, for example an instance admin, in `php artisan tinker`:

    ```php
    Qiick\Audit\Audit::acknowledgeHistoricalGaps(
        null, // the instance chain; use the organisation ID for its chain
        [1], // the first_position of each gap you reviewed
        '', // write the reason of your review here: a blank reason is refused
        App\Models\User::query()->where('email', 'admin@example.com')->sole(),
    );
    ```

    `signaculum:upgrade` prints this call for each chain with its positions and an empty reason. The call refuses a blank reason, so it runs only after you have written one. It logs the review with the reviewer as causer. Pass only positions from the report you reviewed, so a gap that appears later needs its own review.

4. Run `php artisan audit:verify --json` again. It exits `0` when `reviews` and `breaks` are empty.

##### Audit chain initialisations

From Audit 1.0.0-rc.17, the evidence migration records a signed initialisation for each chain it signs, and the first seal of a chain records one when its oldest entry is more than 65 minutes old. `php artisan audit:verify --json` lists them under `initialisations`, with the chain, `organisation_id`, `sequence`, `created_at` and `is_acknowledged`. While one awaits review and nothing else fails, it exits `2`. `signaculum:upgrade` accepts that report, completes and prints one call per initialisation. It counts the report only when it matches the exit code: findings with `1`, a pending initialisation with `2`, neither with `0`.

1. List the initialisations with `php artisan audit:verify --json`.
2. Acknowledge only records dated at this upgrade. Compare each chain with the backup or export taken before the upgrade. Any other record means the chain was signed again: treat it as an incident, check the deploy log and the `migrations` table, and do not acknowledge it before that.
3. Record one acknowledgement per record with a reason and a stored reviewer, for example an instance admin, in `php artisan tinker`:

    ```php
    Qiick\Audit\Audit::acknowledgeChainInitialisation(
        null, // the instance chain; use the organisation ID for its chain
        1, // the sequence from the report
        '', // write the reason of your review here: a blank reason is refused
        App\Models\User::query()->where('email', 'admin@example.com')->sole(),
    );
    ```

    The call writes a `chain-initialisation-acknowledged` entry with the reviewer as causer.

4. Run `php artisan audit:verify --json` again. It exits `0` when `breaks` and `reviews` are empty and every initialisation is acknowledged.

#### 26 December release candidates

Before starting the upgraded release, follow the [one-time Outbound cutover, rollback and erasure instructions](../UPGRADING.md#26-december-release-candidates).

#### 25 December release candidates

**Before you deploy, run `php artisan config:clear`.** A configuration cache built with the old version holds the removed key `oidc.remember`, and the new version does not start with it. If the app already stopped with `oidc.remember was removed`, delete `bootstrap/cache/config.php`. Rebuild the cache after the deploy.

Then deploy, run `php artisan signaculum:upgrade --force` and restart long-lived workers.

- **MySQL and MariaDB:** the upgrade widens `activity_log.description`. It copies the whole table, and every request or job that logs an event waits until the copy ends. Externa measured 85 seconds on MySQL with 1.9 million entries. Deploy in a quiet period if your log is large.

#### 24 December release candidates

**Before you deploy, run `php artisan settings:verify` on the version you have now.** The new `laravel-settings` no longer reads secrets in the formats of its betas (`v2` and `laravel-v1`). If the command reports secrets without row binding, run `php artisan settings:reencrypt` and verify again, still on the old version. If you already deployed, follow [Legacy secrets](https://github.com/qiick-io/laravel-settings/blob/v1.0.0-rc.6/UPGRADING.md#legacy-secrets).

Then deploy, run `php artisan signaculum:upgrade --force` and restart long-lived workers. One package migration adds the table `settings_group_revisions`. Existing settings do not change.

What else changes:

- **API key settings.** The app does not start when `API_KEYS_ROTATION_GRACE_HOURS` is above `API_KEYS_ROTATION_MAX_GRACE_HOURS`. If you set the maximum to 0, set the grace to 0 too. The upper limits are 8,760 hours for both, 36,500 for `API_KEYS_EXPIRY_NOTICE_DAYS` and `API_KEYS_LEGACY_WARN_DAYS_BEFORE`, and 86,400 for `API_KEYS_EXPIRY_CLAIM_LEASE_SECONDS`.
- **API key quotas.** `php artisan api-keys:check` now warns when the quotas share the default cache store, because `cache:clear` then resets them. The warning does not stop the upgrade. To give them their own store, see the [package upgrade guide](https://github.com/qiick-io/laravel-api-keys/blob/v1.0.0-rc.8/UPGRADING.md#100-rc8).
- **Passwords.** A new password that is only spaces, the account's own email address, or a repeated word such as `signaculum` is refused, also with digits or symbols added to the address or word.

#### 22 December release candidates

There is no migration. Before deploying:

1. Check the environment values these packages now refuse at boot. Leave `AUDIT_CHAIN_KEY` unset or give it a 32-byte key; a blank value stops the application. The `OUTBOUND_*` timeouts, payload limit and signature limit must be positive integers, and `OUTBOUND_WEBHOOK_RETRY_AFTER_CAP_SECONDS` cannot be negative. The `HTTP_BASICS_*` numbers must be whole numbers.
2. Let running webhook deliveries finish and stop the queue workers. Jobs queued by the old build may contain an audit row's personal salt, so let the queue drain, and purge failed jobs that hold audit models (`php artisan queue:flush` removes all failed jobs).
3. Deploy, then run `php artisan signaculum:upgrade --force`. It clears the application cache, runs the package checks and restarts the queue. Restart workers and the scheduler together.

API Keys `1.0.0-rc.5` fixes GHSA-xv4f-7x24-x8gj. Deploy it to every web server together, because they share the quota counters. The counters need a cache store that all processes share: `database` (the default) or `redis`. `API_KEYS_CACHE_STORE` wins over `CACHE_STORE` when it is set, so leave it unset or point it at the same shared store on every server.

- In production, `signaculum:upgrade` stops before migrating when the store that applies is not defined, is `array` or `null`, or a `failover` store that contains one of them.
- `php artisan api-keys:check` on its own refuses `null` everywhere and `array` in production. It names the store that applies.
- The `file` store works on a single server. Both commands accept it, and `api-keys:check` prints a warning.

API Keys `1.0.0-rc.6` adds no migration. Its `api-keys:check` now looks at the store that the limiter really uses, behind `failover` and memoized stores, and exits 1 for `array` in production. [API Keys upgrade guide](https://github.com/qiick-io/laravel-api-keys/blob/v1.0.0-rc.6/UPGRADING.md#100-rc6)

API Keys `1.0.0-rc.7` fixes GHSA-q7j7-787f-6jrg and adds no migration. An allowlist entry that covers the whole IPv4-mapped block, such as `::ffff:0:0/96`, used to allow every IPv4 address. It is now invalid: the form refuses it, and a key that holds one is refused from every address. Before you deploy, list the affected keys with the query in the upgrade guide and replace each one with a new key that lists the IPv4 addresses or ranges it needs. `php artisan api-keys:notify-expiring` now exits 1 when every due notice failed. [API Keys upgrade guide](https://github.com/qiick-io/laravel-api-keys/blob/v1.0.0-rc.7/UPGRADING.md#100-rc7)

Rotating a key without changing its expiry no longer sends the expiry notice again.

Webhook endpoints that point at cloud metadata services are refused even when private webhook URLs are allowed.

A rejected password sign-in takes at least 500 ms. If the password check or the LDAP bind takes longer on your server, raise `AUTH_TIMEBOX_DURATION` (microseconds, up to 5000000).

The daily `passport:purge` job needs no change. Signaculum's version of the command keeps rotated refresh tokens until they have expired and the retention has passed.

#### Laravel Cloud variables to remove

Use the [Laravel Cloud checklist](./runbooks/deploy.md#laravel-cloud-variables-to-remove) before installing the release candidates.

Signaculum disables discovery of both MCP packages and keeps the Passport scope registry limited to its OIDC scopes.

### Upstream OIDC (laravel-oidc 1.0.0-rc.2)

Remove the retired names in the [Laravel Cloud checklist](./runbooks/deploy.md#laravel-cloud-variables-to-remove) before starting Artisan or building a config cache. Keep `OIDC_ISSUER` at its existing value. It identifies Signaculum to its clients.

Run `php artisan signaculum:upgrade`. The two package migrations create `user_identities` and `oidc_logout_revocations`. Existing Signaculum databases have neither table and do not need a reset or legacy-subject import. `oidc:check` checks the resulting schema and reports that upstream OIDC is disabled. A code rollback can leave both new tables in place.

Signaculum keeps the upstream client issuer and credentials separate from its provider issuer. The upstream client's feature switches are audited instance settings and default to off. The upstream sign-in and logout routes stay disabled pending the [upstream IdP broker](https://github.com/qiick-io/signaculum-core/issues/70). Use `oidc:configure` without `--write-env` to check a candidate upstream configuration.

### OIDC access-token scopes

Clients that read the legacy `scopes` array from access tokens should use the RFC 9068 `scope` string. Its values are space-separated, and the claim is omitted when no scope was granted. The array remains during the [OIDC wire-contract overlap](oidc-profile.md#stability). The removal release has yet to be scheduled.

### Dynamic registration and resource indicators

Run the standard upgrade to create the OAuth resource and client scope metadata tables. Existing grants retain the userinfo audience. Leave both features unconfigured to keep existing request behaviour. See [client setup](clients.md#dynamic-client-registration) for the registration switch and token, and the [OIDC profile](oidc-profile.md#resource-indicators) for enabling audiences.

If you roll back after issuing resource-bound grants, revoke those grants before serving token requests on the earlier version. Keep the new metadata tables in place.

### Branding storage and list limits

Branding files now use `FILESYSTEM_DISK`. Files already stored on the local
disk remain readable. Use shared persistent storage when multiple instances
serve the same database. Local signed upload and download routes are disabled.

Organisation membership consumers should follow the pagination links.
The web group editor retrieves member options through bounded searches. See the
[operational trust boundary](operational-trust-boundary.md) for storage and sign-in controls.

### Earlier beta releases

For `1.0.0-beta.1` (first tagged release):

- Fresh installs: `create-project` then `signaculum:install` (migrate is no longer part of `create-project`).
- Trees installed from earlier `develop` snapshots: put this tag's code in place, `composer install --no-dev`, then `signaculum:upgrade` so migrations apply (`activity_log`, `email_login_codes`, `organisations.is_mfa_required`, `webhooks` / `webhook_deliveries`, `api_keys`, and earlier OIDC / org tables).
- New dependency: `spatie/laravel-activitylog`.
- Authentication & security settings replace the old `weak` / `medium` / `strong` password presets with granular fields. Re-save that page after upgrade if you relied on a stored preset; enable “Reject breached passwords” explicitly if you want the HIBP check (it is never implied).
- Email-code login and outbound webhooks need a **queue worker**. Mail (verification, reset, invitations, email codes) and webhook delivery are queued.
- Admin REST API keys are created under Settings → Account → API keys after upgrade; there is no seed key.

## Pre-RC database reset

The pre-RC build edits migrations that shipped in `v1.0.0-beta.1` and replaces the product activity log and settings migrations with the fleet packages' versions. Existing beta databases require a reset. Use the cutover procedure below with the pre-RC code and an empty database. Preserve the old database and configuration as a backup. Users, audit history, settings and other records from the old database stay in that backup and must be recreated where needed.

Keep `APP_KEY` and the Passport keys. Set independent `OIDC_TOKEN_ENCRYPTION_KEY` and `PASSKEYS_USER_HANDLE_SECRET` values with at least 32 bytes each. Run `php artisan signaculum:check` before serving traffic. Re-register applications, webhooks and administrators after initializing the new database.

### Organisation spelling on the wire (beta reset)

The database, models and config already use `organisation`. The remaining `organization` names are now `organisation`: the Admin API paths (`/api/v1/organisations…`), the API key scopes (`organisations:read`, `organisations:write`), the webhook event `organisation.membership_changed` and its payload keys (`organisation_id`, `organisation_slug`), the `organisation_id` field of membership responses, the `can-manage-organisations` permission and the `{{organisation_name}}` invitation template variable. Nothing is deployed, so there is no compatibility alias: reset the beta database (`php artisan migrate:fresh --seed` locally), re-issue API keys with the new scopes, re-subscribe webhooks to the new event, run `php artisan signaculum:sync-permissions`, and update clients and edited invitation templates. The HTML `autocomplete="organization"` token and OIDC claims stay as the specifications define them.

### Breaking Admin API change for beta clients

Update organisation detail and membership requests from `/api/v1/organisations/{slug}` to `/api/v1/organisations/{organisation_id}`. Get the immutable UUID from the `id` returned by `GET /api/v1/organisations` or `POST /api/v1/organisations`. Use that UUID for the organisation path parameter and keep the existing `/memberships` and `/{user_subject}` suffixes. A slug in the organisation path returns 404.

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
