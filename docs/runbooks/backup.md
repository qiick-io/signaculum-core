# Backup and restore

Back up before each upgrade and on the instance's automated backup schedule. Keep the database snapshot, Passport key pair, public issuer configuration, deployment secrets and uploaded branding assets under the same backup identifier. Encrypt backups and restrict their access.

1. Take a consistent database snapshot. For SQLite use the SQLite backup command against the live database, or copy it while the service and workers are stopped. Use the database provider's snapshot or dump tool for server databases.
2. Save `storage/oauth-private.key`, `storage/oauth-public.key` and any uploaded branding files. Preserve `APP_KEY`, applicable `APP_PREVIOUS_KEYS`, `OIDC_TOKEN_ENCRYPTION_KEY` and `PASSKEYS_USER_HANDLE_SECRET` in the secret store.
3. Restore into an empty isolated environment with those files and secrets. Keep outbound delivery paused during a restore drill.
4. Run `php artisan optimize:clear`. Verify `GET /health/ready`, discovery, the expected JWKS and a test client's authorization, refresh and logout.
5. Compare the restored version and backup timestamp with the recovery target before serving traffic.

## Restore drills

| Date       | Version                | Result                                                                                                                                                   | Time to restore |
| ---------- | ---------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------- |
| 2026-12-06 | Pre-RC workspace build | Isolated SQLite snapshot restored. The instance setting, encrypted setup state and original signing key were readable. Audit and settings checks passed. | 3 seconds       |
