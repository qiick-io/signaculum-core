# Upgrading Signaculum

See the [Signaculum upgrade guide](docs/upgrade.md) for the standard steps and earlier releases.

## Password recovery after an email change

Password reset links work only for a verified current address. Local accounts with an unfinished email change or pending initial verification are affected. The forgot-password form still shows the usual confirmation when it sends no link. LDAP accounts continue to recover their passwords through the directory.

Before upgrading, run this read-only query on the Signaculum database to identify accounts with a pending verification. Look up the returned email addresses under **Administration → Users**.

```sql
SELECT subject, email
FROM users
WHERE email_verified_at IS NULL
  AND deleted_at IS NULL
  AND (ldap_guid IS NULL OR ldap_guid = '');
```

People who can sign in can use **Resend verification email** on the verification prompt and open the link while signed in. If they cannot sign in, an instance administrator with permission to edit users can set a new password from **Administration → Users** and share it through a trusted channel. Setting the password revokes the person's existing sessions and grants. They can then sign in and verify their address.

Newly provisioned local users, including the first owner, also verify their addresses before using verified-only pages. Configure a delivery mailer in the runtime environment before first-run setup so the owner can receive the link.

Activity log and personal data exports now require separate identity confirmation for each download. A bookmark can still open the confirmation prompt. Scripts relying on an existing browser session must use the interactive download flow.

## Trusted proxies: no catch-all

Signaculum now refuses to boot when `TRUSTED_PROXIES` holds `*`, `**`, `0.0.0.0/0` or `::/0`. Every request and Artisan command fails with a message naming the entry. Before you upgrade, replace a catch-all with the addresses of your reverse proxies as the app sees them, for example `127.0.0.1` for a proxy on the same host. On Laravel Cloud, leave `TRUSTED_PROXIES` empty. See [Deploy](docs/runbooks/deploy.md).

## 31 December release candidates

The standard upgrade installs Access rc.15, OIDC rc.14, API Keys rc.12, Outbound rc.9, Audit rc.17, HTTP Basics rc.10, Settings rc.9, MCP OAuth rc.12 and Excubia Core rc.9. Outbound adds the table `webhook_worker_time`. The other packages add no migration.

1. Back up the database, including the audit tables, and keep `AUDIT_CHAIN_KEY` and `AUDIT_CHAIN_PREVIOUS_KEYS` available. Stop the queue workers and the scheduler.
2. If you published `config/cors.php`, rename every camelCase key to its snake_case form (`allowedOrigins` to `allowed_origins`, and so on). The app no longer boots with one. Signaculum ships no `config/cors.php`.
3. Deploy and run `php artisan signaculum:upgrade --force`.
4. Run `php artisan audit:verify --json`. Exit `2` means the audit chains verify, but a chain evidence initialisation awaits review. An install whose audit log predates Audit 1.0.0-rc.14 gets one per chain with sealed rows, and so does the first seal of a chain whose oldest entry is more than 65 minutes old. `signaculum:upgrade` completes in that case and prints one call per initialisation. Follow [Audit chain initialisations](docs/upgrade.md#audit-chain-initialisations). Exit `1` still means breaks or historical gaps.
5. Restart the queue workers and the scheduler. Until each initialisation is acknowledged, the activity log purge leaves that chain alone and reports its run as failed.

What else changes:

- **API keys of a deactivated or recovered person.** Deactivating a person now revokes the API keys they own for good with reason `admin`, or `system` for LDAP sync and account deletion. Reactivation does not restore them. Replacing a lost second factor with a recovery code revokes them with reason `security`, together with the person's OIDC grants and other browser sessions. An admin reset of two-factor authentication revokes them with reason `two_factor_reset`. Deactivating a person also revokes the instance Admin API keys they created; before, those keys were only refused while the person was inactive. Integrations on such keys need a new key from another admin. Organisation, service and agent keys stay valid.
- **Audit break acknowledgement.** `Audit::acknowledgeHistoricalBreak()` now needs a reason and the stored reviewer: `Audit::acknowledgeHistoricalBreak($organisationId, $position, $reason, $reviewer)`.
- **Monitoring.** If a monitor runs `audit:verify`, treat exit `2` as a pending review, not as a break.
- **`AUDIT_CHAIN_PREVIOUS_KEYS`.** An entry can carry the date the key stopped signing: `base64:<old key>@2026-12-31T12:00:00Z`. Boot refuses a malformed entry. See the [Audit upgrade notes](https://github.com/qiick-io/laravel-audit/blob/v1.0.0-rc.17/UPGRADING.md#from-100-rc16-to-100-rc17).
- **Webhook endpoint headers** can no longer set `Content-Length`, `Transfer-Encoding`, `Connection`, `Expect`, `TE`, `Upgrade` or `Proxy-Authorization`. Outbound keeps needing `proc_open` and a PHP CLI on the `PATH`. The Docker image already allows both.

## Excubia Core 1.0.0-rc.7

- For optional report pushes, set `EXCUBIA_APP_URL` in the same process environment as `EXCUBIA_APP_TOKEN`. A missing or blank environment URL now makes `php artisan excubia:push` exit with code `2` before sending.
- The exit codes keep their meanings. Rejected inputs can now return `2`, and additional upstream failures can return `3` for strict checks or failed push deliveries.
- If you collect runtime or exception data, review saved filters and searches. Cache keys now group by their first segment, and exception messages and SQL are masked more broadly. See the [Excubia upgrade notes](https://github.com/qiick-io/excubia-core/blob/v1.0.0-rc.7/UPGRADING.md#100-rc6-to-100-rc7).

## 28 December release candidates

The standard upgrade installs OIDC rc.11, HTTP Basics rc.8, Outbound rc.8, Excubia Core rc.5, Settings rc.8 and API Keys rc.11. These updates add no database migrations to the previous Signaculum lockfile.

- If you push Excubia reports through a firewall or proxy, allow `/api/v1/reports`, `/api/v1/runtime` and `/api/v1/exceptions`. See the [Excubia upgrade notes](https://github.com/qiick-io/excubia-core/blob/v1.0.0-rc.5/UPGRADING.md#push-endpoints-336).
- Excubia Core rc.4 changed the default schedule for `excubia:heartbeat` and, when runtime or exception monitoring is enabled, `excubia:push-runtime` to every 15 minutes. Keep Laravel's scheduler running every minute. Set `EXCUBIA_PUSH_INTERVAL_MINUTES` on the receiving Excubia app to at least the longest configured push interval, or keep the one-minute schedule until the receiver supports that setting. See the [Excubia schedule upgrade notes](https://github.com/qiick-io/excubia-core/blob/v1.0.0-rc.5/UPGRADING.md#heartbeat-push-cadence-and-buffers-335).
- Remove trailing dots from any hosts in `HTTP_BASICS_OUTBOUND_HOSTS` before restarting. Run `php artisan http-basics:check` to validate the configuration. See the [HTTP Basics upgrade notes](https://github.com/qiick-io/laravel-http-basics/blob/v1.0.0-rc.8/UPGRADING.md#100-rc6).
- Review the [API Keys rc.11 upgrade notes](https://github.com/qiick-io/laravel-api-keys/blob/v1.0.0-rc.11/UPGRADING.md#100-rc11) for exposed keys and trusted proxies.

## 26 December release candidates

Outbound rc.6 converts existing webhook secrets, headers and delivery bodies to a row-bound format. The conversion and strict Outbound check commit together with a database record that closes the cutover. Later upgrades and Docker starts refuse legacy rows, even if an operator repeats the cutover option. See [GHSA-rhg7-5ff2-679h](https://github.com/qiick-io/laravel-outbound/security/advisories/GHSA-rhg7-5ff2-679h).

1. Stop HTTP traffic, queue and webhook delivery workers, and the scheduler. Back up the database and keep its `APP_KEY` and any previous keys separately. Keep every old process stopped through the upgrade. If you suspect anyone has tampered with the database, follow the [Outbound recovery instructions](https://github.com/qiick-io/laravel-outbound/blob/v1.0.0-rc.6/UPGRADING.md#encrypted-columns) before proceeding.
2. Deploy the new code and dependencies. Keep `OUTBOUND_ACCEPT_LEGACY_ENCRYPTION` unset in the environment and in `.env`.
3. For a host installation with trusted rc.5 data, clear stale configuration, apply the additive cutover-record migration, and dry-run the conversion.

    ```bash
    php scripts/clear-config-cache.php &&
    php artisan migrate --force &&
    php artisan signaculum:upgrade-outbound --convert-legacy --dry-run
    ```

    Investigate any reported rows before running the upgrade.

    ```bash
    php artisan signaculum:upgrade --force --convert-legacy-outbound
    ```

4. For Docker, run the preflight with the new image. Keep the same database and storage volumes.

    ```bash
    docker compose run --rm --entrypoint sh signaculum -ec '
      php scripts/clear-config-cache.php
      php artisan migrate --force
      php artisan signaculum:upgrade-outbound --convert-legacy --dry-run
    '
    ```

    After the preflight succeeds, upgrade in a one-off container before normal startup.

    ```bash
    docker compose run --rm --entrypoint sh signaculum -ec '
      php scripts/clear-config-cache.php
      php artisan signaculum:upgrade --force --convert-legacy-outbound
    ' &&
    docker compose up -d
    ```

5. Rebuild the configuration cache if used, then resume traffic, workers, and the scheduler together. API key quota windows start again once. Keep the scheduler running to prune expired quota rows when the cache store uses a database.

If the conversion or its Outbound check fails, both the ciphertext changes and the cutover record roll back. Correct the problem before retrying. If a later deployment step fails after the cutover commits, keep the old release stopped and finish deploying rc.6, or restore the pre-upgrade database backup with its matching keys before resuming rc.5. For installations without legacy rows and for later upgrades, use the standard upgrade command without the cutover option.

Audit rc.12 expands secret redaction for new entries. Use the [audit upgrade query](https://github.com/qiick-io/laravel-audit/blob/v1.0.0-rc.12/UPGRADING.md#find-erased-entries-that-php-cannot-decode) to check historical erasures from before #143. Repeat affected erasures with the same identifiers, respecting legal holds. For erasures done on Settings rc.5 or older after the revision table existed, follow the [settings upgrade guide](https://github.com/qiick-io/laravel-settings/blob/v1.0.0-rc.7/UPGRADING.md#100-rc6-to-100-rc7) to repeat the erasures or clear orphaned revisions.

## Upgrading from a beta

Follow the [Signaculum beta database cutover](docs/upgrade.md#beta-database-cutover-100-beta2) or the [Outbound beta schema guide](https://github.com/qiick-io/laravel-outbound/blob/v1.0.0-rc.6/UPGRADING.md#upgrading-from-a-beta) for an Outbound schema mismatch.
