### Security

- Adopt Laravel Outbound rc.6 for GHSA-rhg7-5ff2-679h and Laravel Audit rc.12 for expanded secret redaction.

### Upgrade notes

- Back up the database and stop traffic, workers and the scheduler before deploying. `signaculum:upgrade` and Docker with `RUN_MIGRATIONS=true` convert existing webhook ciphertext before running the Outbound check. API key quota windows start again once. Check earlier audit and settings erasures as described in the [upgrade guide](docs/upgrade.md#26-december-release-candidates).
