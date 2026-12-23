### Fixed

- **Invitation and sign-in code emails.** The email is sent again when a queue worker is killed in mid-job or the mail server is briefly down, up to three attempts. Before, it was lost after the first one.
- **LDAP sync.** A sync that takes more than 90 seconds is no longer handed to a second worker while it runs. The default `retry_after` of the queue is now 150 seconds.

### Upgrade notes

- If you set `DB_QUEUE_RETRY_AFTER` or `REDIS_QUEUE_RETRY_AFTER`, use 150 or more.
