# Activity log

The activity log records sign-ins, changes to accounts, applications and settings, and Admin API writes. `qiick/laravel-audit` stores it, links its entries in a tamper-evident chain and purges it.

## Retention settings

An instance admin sets how long entries are kept in **Settings → General → Activity log retention**. Each change is recorded in the activity log with its old and new value.

| Setting                     | Default | Accepts             | Effect                                                                                                          |
| --------------------------- | ------- | ------------------- | --------------------------------------------------------------------------------------------------------------- |
| Latest entries kept per log | 10,000  | 0 or more           | The newest entries of each log stay even past the maximum age. With 0, the maximum age applies to every entry   |
| Maximum age (days)          | 365     | 365 to 365,000      | Older entries are deleted                                                                                       |
| Maximum entries             | none    | empty, or 1 or more | Above this total, the purge deletes the oldest entries that no other rule protects. Leave it empty for no limit |

The defaults suit most instances. Set a maximum number of entries only when the database has little space, and raise the maximum age when a policy requires a longer audit trail.

No setting shortens these limits:

- every entry is kept for 365 days;
- entries in the `auth`, `security`, `access` and `api-keys` logs are kept for 730 days;
- entries under a legal hold (`activity_log.retain_until` in the future) are kept until it ends;
- records of user erasures are kept forever.

The log can therefore stay above the maximum number of entries. The settings page says so after such a purge.

## The daily purge

The scheduler purges the log every day at 03:00 UTC, on one server, and adds one `activity_purged` entry with the result. The settings page shows the last result and whether the purge can run.

One run deletes at most 20,000 entries and starts no new delete after 30 seconds. When entries are left over, the settings page says so and the next daily run continues. To finish sooner, run `php artisan audit:prune` again.

The scheduled run also stops when it waits 5 seconds for a lock or when a query takes 10 seconds, so that it does not hold up other scheduled tasks. On MySQL, a delete that is already running has no time limit. A stopped run is recorded as failed, and the next daily run tries again.

| Command                             | Purpose                                                                        |
| ----------------------------------- | ------------------------------------------------------------------------------ |
| `php artisan audit:prune`           | Purges now with the saved settings. The result is only printed                 |
| `php artisan audit:prune --dry-run` | Shows what a purge would delete                                                |
| `php artisan audit:check`           | Checks the configuration, the cache locks and the table; runs at every upgrade |

### Cache store

The purge requires a cache store with shared locks. Keep `CACHE_STORE=database` (the default) or use `redis`, with the same backend and `CACHE_PREFIX` on every server. With `array`, `null` or a `failover` store that contains one of them, the purge does not run, the settings page shows **Not ready** and `audit:check` stops `signaculum:upgrade`.

## Failed sign-ins

A failed sign-in stores a keyed hash of the typed email (`identifier_hash`), never the email itself. Attempts on the same account have the same hash. The key comes from `APP_KEY`: after you rotate it, keep the old key in `APP_PREVIOUS_KEYS`, so that account erasure still finds the older entries.
