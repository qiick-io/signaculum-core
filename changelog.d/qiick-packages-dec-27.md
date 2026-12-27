### Security

- **Authorization.** `qiick/laravel-access` 1.0.0-rc.10 fixes GHSA-7rvv-w5rp-w6m2. It also limits identity confirmation to 60 submissions per account each minute and tightens relation-backed resource constraints and erasure.
- **MCP OAuth.** `qiick/laravel-mcp-oauth` 1.0.0-rc.11 fixes GHSA-h4cv-jrq6-fh72. Signaculum does not run its provider, so this only keeps the installed dependency free of the advisory.
- **Webhooks and outbound requests.** `qiick/laravel-outbound` 1.0.0-rc.7 fixes GHSA-m74w-v24f-9vjr. Webhook DNS lookups now have a time limit, and every webhook POST times out after at most 15 seconds, including endpoints that stored a longer timeout.

### Upgrade notes

- **Allow `proc_open` for PHP** on the web, queue worker and scheduler processes before you deploy, then run `php artisan signaculum:upgrade --force`. One package migration adds the table `webhook_encryption_conversions`. See the [upgrade guide](docs/upgrade.md#27-december-release-candidates).
