# Deploy, upgrade and rollback

Commands in order, and what success looks like after each one (fleet convention F30). For version-specific notes, read [Upgrade](../upgrade.md) and the matching section of [CHANGELOG](../../CHANGELOG.md) first.

## Deploy or upgrade

1. Back up first: database dump, `storage/oauth-*.key`, the `signing_keys` table and a sealed copy of `.env` ([Key rotation and backup](../key-rotation-and-backup.md)).

    The daily activity log purge (03:00 UTC) permanently removes the IP address, user agent and sign-in identifier from kept entries older than both the maximum age and 730 days. To keep them, set `AUDIT_KEEP_VISITOR_DETAILS=true` in the environment before the deployment. Older versions ignore it, so you can set it early. [Activity log](../activity-log.md#personal-details-of-old-entries)

2. Put the new release in place (`git checkout vX.Y.Z` or the new image) and install its dependencies:

    ```bash
    composer install --no-dev --optimize-autoloader
    npm ci
    npm run build
    ```

    When the release bumps `qiick/laravel-oidc` to 1.0.0-rc.13 or later, flush caches and queues that may still hold a serialized `ProviderConfigurationData` from an earlier package version and drain workers **before** you restart traffic. See [UPGRADING.md](../../UPGRADING.md).

3. Run the upgrade command:

    ```bash
    php artisan signaculum:upgrade --force
    ```

    It clears a stale on-disk configuration cache first (refusing to trust a cache it did not build), re-checks before migrating, runs migrations, `signaculum:sync-permissions`, version-specific steps and `api-keys:check`, then clears runtime caches and restarts the queue. Success is a **zero exit status** ending in `Upgrade complete.`. A package `:check` failure prints the exact remedy; a failure inside a child process prints only the step name and exit status, so re-run the failing Artisan command directly for its full message. Do not start a second upgrade while one is running: the second waits briefly, then exits with `Another signaculum:upgrade is already running`.

    The upgrade never builds a configuration, route, event or view cache. Leave that to the deploy pipeline.

4. Rebuild the configuration cache in the **deploy pipeline**, not in the upgrade, only when the cache will select the same dotenv files as production boots:

    - Export `APP_ENV` in the **real process environment** (platform or host env vars, the way Laravel Cloud injects them), not only as a key inside `.env`. A value that exists only in `.env` can make `config:cache` load `.env.production` and bake the wrong database target into the cache.
    - Use the same exported `APP_ENV` (or explicit `--env=`) for the build, `optimize` / `config:cache` and runtime.
    - After caching, verify the effective target with `php artisan about` or `php artisan env` before treating the deploy as successful.
    - If those inputs cannot be kept identical, **leave the deployment uncached** (`config:clear`, no `config:cache`) rather than shipping a wrong cache. Laravel Cloud does not persist deploy-time cache writes into the running app, so the build must produce the cache that will ship.

    If Artisan cannot boot on a stale cache before the upgrade runs, delete `bootstrap/cache/config.php` with `php scripts/clear-config-cache.php` and retry. `APP_CONFIG_CACHE` pointing at a different path is only a temporary bypass: clear or rebuild the real cache path before normal service.

5. Run `php artisan signaculum:check` before serving traffic. Confirm `GET /health/ready` returns `200`, run `php artisan access:check`, `php artisan api-keys:check`, `php artisan audit:check` and `php artisan settings:check`, and sign in as an administrator.

The scheduler also runs `php artisan excubia:check` every day at 04:30 UTC. It checks the installation: debug mode, caches, failed jobs, the scheduler and queue workers, end-of-life versions and known vulnerabilities. If it finds a problem of high severity, the task fails and Laravel writes that to the log. Run the command yourself to read the findings. [What it sends](../privacy.md#telemetry)

To send reports to your Excubia app, set `EXCUBIA_APP_URL` to its HTTPS base URL in the same process environment as `EXCUBIA_APP_TOKEN`. Set both in each process that runs a push, including any deploy hook, CI job or scheduler configured to push. With an environment token, a missing or blank environment URL makes `php artisan excubia:push` exit with code `2` before sending. The command requires the environment URL even when `excubia.json` contains `app.url`.

For a first deployment, configure `APP_KEY`, `OIDC_TOKEN_ENCRYPTION_KEY`, `PASSKEYS_USER_HANDLE_SECRET`, `APP_URL` and the database through the host environment. Generate any missing Passport keys with `php artisan passport:keys` and the initial signing key with `php artisan signaculum:rotate-signing-key`. Once the app is reachable, run `php artisan signaculum:setup-link` in the runtime environment and complete [First run](../install.md#first-run).

For a self-hosted reverse proxy, set `TRUSTED_PROXIES` to the comma-separated IP addresses, or CIDRs dedicated to your proxies, of the trusted hops that supply `X-Forwarded-For`, as the app sees them. A proxy on the same host is `127.0.0.1`. A proxy in another Docker container connects from its address on the shared Docker network, and a proxy on the Docker host reaches a container from the bridge gateway (often `172.17.0.1`). Include Cloudflare's published ranges when it is part of the self-hosted chain. [Cloudflare IP ranges](https://www.cloudflare.com/ips/)

Signaculum refuses to boot when `TRUSTED_PROXIES` holds a catch-all entry (`*`, `**`, `0.0.0.0/0` or `::/0`): with one, any client that reaches the app port could forge its IP address, scheme and host. Keep the app port private and have the edge proxy replace client-supplied forwarding headers with its own.

On Laravel Cloud leave `TRUSTED_PROXIES` empty: Laravel detects Cloud's load balancer itself. When the app is served directly, without a proxy, leave it empty too.

On production HTTPS, Signaculum sends `Strict-Transport-Security: max-age=31536000`. If the proxy already sends HSTS, use the same value or set `SECURITY_HSTS_MAX_AGE_SECONDS=0` to let the proxy send the only header. A trusted proxy that terminates TLS must forward `X-Forwarded-Proto: https`.

## Laravel Cloud variables to remove

For the qiick package RC upgrade, remove the retired variables and replace any zero API key quotas according to the table.

Remove the same keys from self-hosted environments and from published configuration that still reads them. Clear any build-time or runtime cache carrying the old keys.

| Area              | Variables                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                       |
| ----------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| MCP OAuth         | `MCP_OAUTH_ENABLED`, `MCP_OAUTH_CIMD_ENABLED`, `MCP_OAUTH_MIGRATIONS_CLIENT_ORGANISATION_TRIGGER`, `MCP_OAUTH_COMPANION_ENABLED`, `MCP_OAUTH_REVOCATION_ENABLED`. The upgrade saves off, empty and invalid values of the first two as disabled Settings values. Keep those two variables in the upgrade environment until the command succeeds, then remove them. Composer discovery can run during this window. Ordinary boots reject the first three while present. Rename an older `MCP_OAUTH_LOAD_MIGRATIONS` to `MCP_OAUTH_MIGRATIONS_LOAD` only in applications that run the MCP OAuth provider.                                                                                                                                          |
| Outbound webhooks | `OUTBOUND_WEBHOOK_AUTO_DISABLE`, `OUTBOUND_WEBHOOK_AUTO_DISABLE_NO_SUCCESS_DAYS`, `OUTBOUND_WEBHOOK_AUTO_DISABLE_MIN_CONSECUTIVE_FAILURES`, `OUTBOUND_WEBHOOK_AUTO_DISABLE_NOTIFY_OWNER`, `OUTBOUND_WEBHOOK_RESPECT_RETRY_AFTER`, `OUTBOUND_WEBHOOK_RETRY_PRESET`, `OUTBOUND_WEBHOOK_RETRY_JITTER`, `OUTBOUND_WEBHOOK_TIMEOUT_SECONDS`, `OUTBOUND_WEBHOOK_DEFAULT_MAX_CONCURRENCY`, `OUTBOUND_WEBHOOK_ALLOW_RAW_LEGACY_SECRET`, `OUTBOUND_MAX_REDIRECTS`. Use product or endpoint configuration where a documented override is supported.                                                                                                                                                                                                       |
| HTTP basics       | `HTTP_BASICS_SECURITY_ENABLED`, `HTTP_BASICS_X_FRAME_OPTIONS`, `HTTP_BASICS_REFERRER_POLICY`, `HTTP_BASICS_PERMISSIONS_POLICY`, `HTTP_BASICS_CSP_MODE`, `HTTP_BASICS_CSP`, `HTTP_BASICS_CSP_REPORT_ONLY`, `HTTP_BASICS_CSP_REPORT_URI`, `HTTP_BASICS_CSP_PROFILE`, `HTTP_BASICS_CSP_NONCE`, `HTTP_BASICS_HSTS_SUBDOMAINS`, `HTTP_BASICS_HSTS_PRELOAD`, `HTTP_BASICS_BASELINE_ON_API_ROUTES`, `HTTP_BASICS_REQUEST_ID_ACCEPT_FROM`, `HTTP_BASICS_TRUST_WILDCARD_PROXIES`, `HTTP_BASICS_ERROR_FORMAT`, `HTTP_BASICS_PROBLEM_TYPE_BASE_URI`, `HTTP_BASICS_IDEMPOTENCY_KEY_FORMAT`, `HTTP_BASICS_IDEMPOTENCY_REPLAY_HEADER`, `HTTP_BASICS_IDEMPOTENCY_ANON_ENABLED`, `HTTP_BASICS_IDEMPOTENCY_ANON_COMPONENTS`, `HTTP_BASICS_IDEMPOTENCY_DOCS_URL`. |
| Signaculum        | `SECURITY_HEADERS_ENABLED`, `SECURITY_X_FRAME_OPTIONS`, `SECURITY_REFERRER_POLICY`, `SECURITY_PERMISSIONS_POLICY`, `SECURITY_CSP`, `OIDC_REQUIRE_PKCE`, `OIDC_REQUIRE_NONCE`, `OIDC_BACKCHANNEL_LOGOUT_ALLOW_PRIVATE_HOSTS`. Configure browser headers in `config/security.php`.                                                                                                                                                                                                                                                                                                                                                                                                                                                                |
| Upstream OIDC     | Remove `OIDC_ONLY`, `OIDC_JIT`, `OIDC_SSO_ONLY`, `OIDC_FRONTCHANNEL_LOGOUT` and `OIDC_ALLOW_PRIVATE_HOSTS` before boot. Remove the ignored switches `OIDC_ENABLED`, `OIDC_PROVISION_USERS` and `OIDC_AUTO_LINK` too. Keep `OIDC_ISSUER` for the Signaculum provider.                                                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| Access            | `ACCESS_USE_PACKAGE_GATE`, `ACCESS_GATE_SHADOW`, `ACCESS_GATE_SHADOW_LOG_CHANNEL`.                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                              |
| API rate limits   | Unset `API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE` and `API_KEYS_FAILED_ATTEMPTS_PER_MINUTE` if set to `0`, or replace those values with positive quotas. The RC refuses zero API key quotas at boot. Replace a zero `API_ADDRESS_RATE_LIMIT_PER_MINUTE` with a positive quota or leave it unset to use 60 requests per minute.                                                                                                                                                                                                                                                                                                                                                                                                                     |

## MySQL 8.4 on a 1 GiB database instance

Start with a 128 MiB InnoDB buffer pool, a 64 MiB TempTable RAM limit and 40 connections. Size the connection limit against the combined maximum of web workers, queue workers, the scheduler, health checks and operator connections. Monitor `Threads_connected`, `Max_used_connections`, `Created_tmp_disk_tables` and the instance's memory during normal traffic and scheduled maintenance. Leave room for MySQL's per-connection allocations and filesystem cache. TempTable may spill to disk, so leave space on the database volume. [MySQL memory use](https://dev.mysql.com/doc/refman/8.4/en/memory-use.html) · [Temporary table limits](https://dev.mysql.com/doc/refman/8.4/en/internal-temporary-tables.html)

Use the default non-persistent database connections. Laravel reconnects on the first query or transaction start when it detects a stale connection after the database wakes. An interrupted open transaction can fail and roll back. Check `GET /health/ready` if the database remains unreachable.

A `queue:work` daemon whose cache or queue is on MySQL keeps polling through a short disconnect. If maintenance status is unreadable it waits before reserving work, keeps the last readable restart signal, and backs off. After eight failed iterations it exits with an error so the supervisor can replace the process. Schema errors still surface. Delivery is at-least-once: a job reserved when MySQL drops is not acknowledged until it finishes, so `retry_after` can make another worker run it again. A SIGTERM that arrives while `getNextJob` is reading the queue can still reserve one job; that matches stock Laravel, which checks `shouldQuit` after the job. A job class `$timeout` wins over the worker `--timeout`: the LDAP sync may run for 120 seconds. Keep `DB_QUEUE_RETRY_AFTER`, `REDIS_QUEUE_RETRY_AFTER` and `BEANSTALKD_QUEUE_RETRY_AFTER` (180 by default), and the visibility timeout of an SQS queue, above both. On Laravel Cloud, configure a Custom worker with `php artisan queue:work database --sleep=1 --tries=3 --timeout=60`. The workers do not poll `queue:pause` (two cache reads per loop saved), so `queue:pause` and `queue:resume` refuse with an error: stop the workers to contain a runaway job. For a disposable beta database reset, stop the queue workers and the scheduler first, then start them again after upgrade and `signaculum:check`.

Run the scheduler so `passport:purge` runs daily. It commits batches separately, retains token-family replay evidence while it is needed and can be rerun after an interruption. If a backlog develops, run the command during a quiet period and let it finish before starting a second run.

## Rollback

- **Code only** (the new release broke something and its migrations were expand-only, F21): put the previous release back, run `composer install --no-dev`, `php artisan optimize:clear` and `php artisan queue:restart`. The schema stays and the previous release works with it. Personal details that an activity log purge has already removed stay gone: they need the backup from step 1.
- **Code and data** (a migration damaged data or contracted a column): put the app in maintenance mode (`php artisan down`), restore the backup from step 1, put the previous release back and run `php artisan up`. A beta database cutover cannot be rolled back this way; see [Upgrade](../upgrade.md#beta-database-cutover-100-beta2).

Write down what happened in the incident log.
