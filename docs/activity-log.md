# Activity log

The activity log records sign-ins, changes to accounts, applications and settings, and Admin API writes. `qiick/laravel-audit` stores it, links its entries in a tamper-evident chain and purges it.

## Retention settings

An instance admin sets how long entries are kept in **Settings → General → Activity log retention**. Each change is recorded in the activity log with its old and new value.

| Setting                     | Default | Accepts             | Effect                                                                                                                                                                                                                              |
| --------------------------- | ------- | ------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Latest entries kept per log | 10,000  | 0 or more           | The newest entries of each log stay even past the maximum age, but permanently [lose personal details](#personal-details-of-old-entries) once older than both that age and 730 days. With 0, the maximum age applies to every entry |
| Maximum age (days)          | 365     | 365 to 365,000      | Older entries are deleted                                                                                                                                                                                                           |
| Maximum entries             | none    | empty, or 1 or more | Above this total, the purge deletes the oldest entries that no other rule protects. Leave it empty for no limit                                                                                                                     |

The defaults suit most instances. Set a maximum number of entries only when the database has little space, and raise the maximum age when a policy requires a longer audit trail.

No setting shortens these limits:

- every entry is kept for 365 days;
- entries in the `auth`, `security`, `access` and `api-keys` logs are kept for 730 days;
- entries under a legal hold (`activity_log.retain_until` in the future) are kept until it ends;
- the proof that the audit package adds for each user erasure (`is_erasure_record`) is kept forever, because `audit:verify` needs it. The separate `erasure_completed` entry of the case follows the settings above.

The log can therefore stay above the maximum number of entries. The settings page says so after such a purge.

## The daily purge

The scheduler purges the log every day at 03:00 UTC, on one server, and adds one `activity_purged` entry with the result. The settings page shows the last result and whether the purge can run.

One run processes at most 20,000 entries and stops after about 30 seconds. Entries it deletes and entries it reads to remove [visitor details](#personal-details-of-old-entries) both count. Removing the invited email from old invitations then has its own budget of the same size. When entries are left over, the settings page says so and the next daily run continues. To finish sooner, run `php artisan audit:prune` again.

A run, scheduled or by hand, also stops when it waits 5 seconds for a lock or when a query takes 10 seconds, so that it does not hold up other scheduled tasks. On MySQL, a `DELETE` or `UPDATE` that is already running has no time limit, but a `DELETE` removes at most 1,000 entries and an `UPDATE` changes one. A stopped scheduled run is recorded as failed, and the next daily run tries again.

| Command                             | Purpose                                                                        |
| ----------------------------------- | ------------------------------------------------------------------------------ |
| `php artisan audit:prune`           | Purges now with the saved settings. The result is only printed                 |
| `php artisan audit:prune --dry-run` | Shows what a purge would delete, and how many entries would lose details       |
| `php artisan audit:check`           | Checks the configuration, the cache locks and the table; runs at every upgrade |

### Personal details of old entries

**Latest entries kept per log** can keep an entry for years. Once such an entry is older than the maximum age or 730 days, whichever is longer, the purge therefore permanently removes its IP address, its user agent and the sign-in identifier (the email typed at a failed sign-in or its hash). This applies to every log. At the same age, invitation entries lose the invited email. The entry itself stays, with its date, its event and the account. Entries under a legal hold are not changed until the hold ends.

**This cannot be undone.** Only a database backup taken before that purge can bring the values back. To keep the IP address, user agent and sign-in identifier, set `AUDIT_KEEP_VISITOR_DETAILS=true` in the environment before the first purge that reaches such entries. With Docker Compose, add it to the Compose `.env` and run `docker compose up -d`: a plain `restart` does not read `.env` again. Elsewhere, run `php artisan config:cache` again if you cache the configuration. You then store personal data for longer: check that your privacy notice allows it. The invited email is removed in any case.

The audit chain records each change as an erasure, so `audit:verify` still passes. `php artisan audit:prune` run by hand removes the visitor details too, but not the invited email: the scheduled run does.

### Cache store

The purge requires a cache store with shared locks. Keep `CACHE_STORE=database` (the default) or use `redis`, with the same backend and `CACHE_PREFIX` on every server. With `array`, `null` or a `failover` store that contains one of them, the purge does not run, the settings page shows **Not ready** and `audit:check` stops `signaculum:upgrade`.

## Legal holds and account erasure

Erasing an account never changes entries under a legal hold. If the person has such entries, Signaculum keeps what it needs to find them in `held_activity_erasures`, encrypted. A daily task erases each entry after its hold ends and deletes the record when no hold is left. Of the failed sign-ins that still have the typed email, erasure covers only those from the time the account had the email, because the others can be about another account. Invitation entries are erased only for an invitation that the account accepted. An invitation nobody accepted loses the email with its [age](#personal-details-of-old-entries). Keep old application keys in `APP_PREVIOUS_KEYS` until then: without the key, the task logs an error every day and the entries stay.

## Failed sign-ins

A failed sign-in stores a keyed hash of the typed email (`identifier_hash`), never the email itself. Attempts on the same account have the same hash. The key comes from `APP_KEY`: after you rotate it, keep the old key in `APP_PREVIOUS_KEYS`, so that the personal data export still finds the older entries. Account erasure leaves these entries unchanged, because the hash is a pseudonym. Their personal details expire instead: see [Personal details of old entries](#personal-details-of-old-entries). The export lists when a sign-in with the person's email failed, without the hash, IP address or browser. It covers only attempts after the account got the email and confirmed it, because the address can have belonged to someone else before.
