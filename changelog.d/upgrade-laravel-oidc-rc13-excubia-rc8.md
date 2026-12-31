### Changed

- Bumps `qiick/laravel-oidc` to 1.0.0-rc.13 (from rc.11; rc.12 is not in the lock) and `qiick/excubia-core` to 1.0.0-rc.8. No database migration.

### Upgrade notes

- No operator action needed for laravel-oidc rc.13.
- Exception payloads from Excubia now mask `file:` URLs and standalone absolute paths more broadly; review saved Excubia searches if you ingest exceptions. See the [excubia-core rc.8 notes](https://github.com/qiick-io/excubia-core/blob/v1.0.0-rc.8/UPGRADING.md#100-rc7-to-100-rc8).