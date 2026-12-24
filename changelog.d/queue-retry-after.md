### Fixed

- **LDAP sync.** A sync that takes longer than 90 seconds is no longer picked up by a second queue worker and marked as failed while it still runs: the queue now waits 180 seconds, above the sync's limit of 120.

### Upgrade notes

- If you set `DB_QUEUE_RETRY_AFTER`, `REDIS_QUEUE_RETRY_AFTER`, `BEANSTALKD_QUEUE_RETRY_AFTER` or an SQS visibility timeout, raise it above 120 seconds.
