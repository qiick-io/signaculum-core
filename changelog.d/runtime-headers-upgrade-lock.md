### Fixed

- API, OIDC and error responses now carry `X-Request-Id`.
- API, 404 and 405 responses send `X-Content-Type-Options: nosniff`.
- `outbound:work-deliveries` runs every five seconds, so a backlog is not limited to two deliveries a minute per endpoint. A cron `schedule:run` every minute honours that cadence on Laravel 13.
- A second `signaculum:upgrade` waits briefly for the first, then exits with a clear message instead of failing on a MySQL deadlock. `--sync-upstream` takes that lock before it fetches or merges and keeps it until migrate finishes. A cached configuration still shows the dry-run file list and the merge confirmation, honours `--no-interaction`, and migrate then uses the merged release configuration.
- A cookie-session logout sends `Cache-Control: no-store` again.

### Upgrade notes

- Keep the scheduler on cron `php artisan schedule:run` every minute. On Laravel 13 that command stays alive for the rest of the minute and runs the five-second outbound delivery task. After a deploy, run `php artisan schedule:interrupt` so a `schedule:run` still using the previous code stops.
