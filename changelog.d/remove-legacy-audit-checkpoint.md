### Removed

- `signaculum:upgrade` no longer converts an audit log sealed with a beta of `qiick/laravel-audit`.

### Upgrade notes

- Databases whose audit seals start with `sha256:` cannot be upgraded: the upgrade stops at `audit:check`. Start from a new database. Other databases need no change.
