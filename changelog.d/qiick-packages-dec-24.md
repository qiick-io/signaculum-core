### Security

- **Dependencies.** `qiick/laravel-oidc` 1.0.0-rc.6 fixes GHSA-mx9r-g2h5-v4qc in the auto-link of SSO clients. Signaculum does not use that sign-in path.
- **Stored secrets.** Settings secrets in the formats of the `laravel-settings` betas are no longer read, because a value copied into the row could not be told apart from a real one.

### Changed

- **Qiick packages.** Requires the releases of 2026-12-24 of `laravel-access`, `laravel-api-keys`, `laravel-audit`, `laravel-mcp-oauth`, `laravel-oidc` and `laravel-settings`.

### Upgrade notes

- **Run `php artisan settings:verify` before you deploy**, on the version you have now. Then plan for a table copy of `activity_log` on MySQL and MariaDB. See the [upgrade guide](docs/upgrade.md#24-december-release-candidates).
