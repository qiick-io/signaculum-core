### Security

- Update laravel-outbound to 1.0.0-rc.11, laravel-api-keys to 1.0.0-rc.13, laravel-mcp-oauth to 1.0.0-rc.15, laravel-http-basics to 1.0.0-rc.11 and Excubia Core to 1.0.0-rc.10. Webhook credentials, API key authentication results, idempotency records and OAuth signing material are redacted in dumps, JSON and stack traces, and these objects refuse PHP serialization.
- Webhook delivery pauses a timed-out endpoint with backoff instead of retrying it on every run.

### Upgrade notes

- Run `php artisan signaculum:upgrade --force`: laravel-outbound adds `webhook_endpoints.slow_strikes` and `webhook_endpoints.paused_until`.
