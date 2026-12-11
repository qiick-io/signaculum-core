# Deploy, upgrade and rollback

Commands in order, and what success looks like after each one (fleet convention F30). For version-specific notes, read [Upgrade](../upgrade.md) and the matching section of [CHANGELOG](../../CHANGELOG.md) first.

## Deploy or upgrade

1. Back up first: database dump, `storage/oauth-*.key`, the `signing_keys` table and a sealed copy of `.env` ([Key rotation and backup](../key-rotation-and-backup.md)).
2. Put the new release in place (`git checkout vX.Y.Z` or the new image) and install its dependencies:

    ```bash
    composer install --no-dev --optimize-autoloader
    npm ci
    npm run build
    ```

3. Run the upgrade command:

    ```bash
    php artisan signaculum:upgrade --force
    ```

    It clears a stale on-disk configuration cache first (refusing to trust a cache it did not build), re-checks before migrating, runs migrations, `signaculum:sync-permissions`, version-specific steps and `api-keys:check`, then clears runtime caches and restarts the queue. Success is a **zero exit status** ending in `Upgrade complete.`. A package `:check` failure prints the exact remedy; a failure inside a child process prints only the step name and exit status, so re-run the failing Artisan command directly for its full message.

    The upgrade never builds a configuration, route, event or view cache. Leave that to the deploy pipeline.

4. Rebuild the configuration cache in the **deploy pipeline**, not in the upgrade, only when the cache will select the same dotenv files as production boots:

    - Export `APP_ENV` in the **real process environment** (platform or host env vars, the way Laravel Cloud injects them), not only as a key inside `.env`. A value that exists only in `.env` can make `config:cache` load `.env.production` and bake the wrong database target into the cache.
    - Use the same exported `APP_ENV` (or explicit `--env=`) for the build, `optimize` / `config:cache` and runtime.
    - After caching, verify the effective target with `php artisan about` or `php artisan env` before treating the deploy as successful.
    - If those inputs cannot be kept identical, **leave the deployment uncached** (`config:clear`, no `config:cache`) rather than shipping a wrong cache. Laravel Cloud does not persist deploy-time cache writes into the running app, so the build must produce the cache that will ship.

    If Artisan cannot boot on a stale cache before the upgrade runs, delete `bootstrap/cache/config.php` with `php scripts/clear-config-cache.php` and retry. `APP_CONFIG_CACHE` pointing at a different path is only a temporary bypass: clear or rebuild the real cache path before normal service.

5. Run `php artisan signaculum:check` before serving traffic. Confirm `GET /health/ready` returns `200`, run `php artisan access:check`, `php artisan api-keys:check`, `php artisan audit:check` and `php artisan settings:check`, and sign in as an administrator.

For a first deployment, configure `APP_KEY`, `OIDC_TOKEN_ENCRYPTION_KEY`, `PASSKEYS_USER_HANDLE_SECRET`, `APP_URL` and the database through the host environment. Generate any missing Passport keys with `php artisan passport:keys` and the initial signing key with `php artisan signaculum:rotate-signing-key`. Once the app is reachable, run `php artisan signaculum:setup-link` in the runtime environment and complete [First run](../install.md#first-run).

For a self-hosted reverse proxy, set `TRUSTED_PROXIES` to the comma-separated IP addresses or CIDRs of the trusted hops that supply `X-Forwarded-For`. Use `*` only if a trusted proxy sanitizes the forwarding headers and is the sole path to the origin. Leave the setting empty on Laravel Cloud to use Laravel's managed proxy detection. Include Cloudflare's published ranges when it is part of the self-hosted chain. [Cloudflare IP ranges](https://www.cloudflare.com/ips/)

## MySQL 8.4 on a 1 GiB database instance

Start with a 128 MiB InnoDB buffer pool, a 64 MiB TempTable RAM limit and 40 connections. Size the connection limit against the combined maximum of web workers, queue workers, the scheduler, health checks and operator connections. Monitor `Threads_connected`, `Max_used_connections`, `Created_tmp_disk_tables` and the instance's memory during normal traffic and scheduled maintenance. Leave room for MySQL's per-connection allocations and filesystem cache. TempTable may spill to disk, so leave space on the database volume. [MySQL memory use](https://dev.mysql.com/doc/refman/8.4/en/memory-use.html) · [Temporary table limits](https://dev.mysql.com/doc/refman/8.4/en/internal-temporary-tables.html)

Use the default non-persistent database connections. Laravel reconnects on the first query or transaction start when it detects a stale connection after the database wakes. An interrupted open transaction can fail and roll back. Check `GET /health/ready` if the database remains unreachable and let the process supervisor restart a queue worker that exits.

Run the scheduler so `passport:purge` runs daily. It commits batches separately, retains token-family replay evidence while it is needed and can be rerun after an interruption. If a backlog develops, run the command during a quiet period and let it finish before starting a second run.

## Rollback

- **Code only** (the new release broke something and its migrations were expand-only, F21): put the previous release back, run `composer install`, `php artisan optimize:clear` and `php artisan queue:restart`. The schema stays and the previous release works with it.
- **Code and data** (a migration damaged data or contracted a column): put the app in maintenance mode (`php artisan down`), restore the backup from step 1, put the previous release back and run `php artisan up`. A beta database cutover cannot be rolled back this way; see [Upgrade](../upgrade.md#beta-database-cutover-100-beta2).

Write down what happened in the incident log.
