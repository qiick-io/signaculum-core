### Fixed

- API, OIDC and error responses now carry `X-Request-Id`.
- API, 404 and 405 responses send `X-Content-Type-Options: nosniff`.
- `outbound:work-deliveries` runs every five seconds, so a backlog is not limited to two deliveries a minute per endpoint. The scheduler must run with `php artisan schedule:work`.
- A second `signaculum:upgrade` waits briefly for the first, then exits with a clear message instead of failing on a MySQL deadlock.

### Upgrade notes

- Run the scheduler with `php artisan schedule:work`. A cron `schedule:run` every minute does not honour the five-second outbound delivery cadence.
