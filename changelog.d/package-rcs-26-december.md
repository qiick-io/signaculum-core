### Security

- Adopt Laravel Outbound rc.6 for GHSA-rhg7-5ff2-679h and Laravel Audit rc.12 for expanded secret redaction.

### Upgrade notes

- Stop traffic, workers and the scheduler, then back up the database before deploying. Use `signaculum:upgrade --force --convert-legacy-outbound` once for trusted rc.5 webhook ciphertext, including in a one-off Docker container before startup. The conversion and its check commit together. API key quota windows start again once. See the [cutover, rollback and erasure instructions](UPGRADING.md#26-december-release-candidates).
