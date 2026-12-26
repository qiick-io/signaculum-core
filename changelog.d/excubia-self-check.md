### Added

- **Daily self-check.** Signaculum checks its own installation every day with `php artisan excubia:check`: debug mode, caches, failed jobs, scheduler, queue workers, end-of-life versions and known vulnerabilities. A problem of high severity goes to the log. The check asks public registries about package names and versions; it sends no personal data ([privacy](docs/privacy.md#telemetry)).

### Upgrade notes

- The self-check needs outgoing HTTPS to endoflife.date, Packagist, GitHub, OSV.dev and the npm registry. Without it, the checks that need these services are skipped and the others still run.
