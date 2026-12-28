### Security

- **Authorization.** `qiick/laravel-access` 1.0.0-rc.10 fixes GHSA-7rvv-w5rp-w6m2. It also limits identity confirmation to 60 submissions per account each minute and tightens relation-backed resource constraints and erasure.
- **MCP OAuth.** `qiick/laravel-mcp-oauth` 1.0.0-rc.11 fixes GHSA-h4cv-jrq6-fh72. Signaculum does not run its provider, so this only keeps the installed dependency free of the advisory.
- **Webhooks and outbound requests.** `qiick/laravel-outbound` 1.0.0-rc.7 fixes GHSA-m74w-v24f-9vjr. Webhook DNS lookups now have a time limit, and every webhook POST times out after at most 15 seconds, including endpoints that stored a longer timeout.
- **Audit log.** `qiick/laravel-audit` 1.0.0-rc.16 includes the fix for GHSA-c6mc-4387-6jgj from rc.14. It signs the retention state and legal holds of sealed entries. A purge that has to skip a damaged chain now cleans the healthy ones and reports the run as failed.

### Upgrade notes

- **Allow `proc_open` for PHP** on the web, queue worker and scheduler processes before you deploy, then run `php artisan signaculum:upgrade --force`. Package migrations add `activity_log.retention_digest`, `audit_chain_evidence` and `webhook_encryption_conversions`, and they sign existing sealed entries. Back up the audit tables and keep the audit signing keys available. See the [upgrade guide](docs/upgrade.md#27-december-release-candidates).
- **Historical audit gaps.** If the activity log was purged before this release, `signaculum:upgrade` completes and lists the gaps that await review. Review them against the pre-upgrade backup and acknowledge them with a reason and a reviewer. See [Historical audit gaps](docs/upgrade.md#historical-audit-gaps). A broken audit chain still stops the upgrade.
