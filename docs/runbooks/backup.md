# Backup and restore

## What is backed up

Back up before each upgrade and on the instance's automated backup schedule. Give the copies of one backup the same identifier. The intervals and retention below are the recommended minimum.

| What                                                                                                                                                                           | Copy goes to             | How often                       | Kept for                       | Encrypted |
| ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ------------------------ | ------------------------------- | ------------------------------ | --------- |
| Database                                                                                                                                                                       | Off the application host | Daily, and before every upgrade | 30 days                        | Yes       |
| `storage/oauth-private.key` and `storage/oauth-public.key`                                                                                                                     | A sealed secret store    | After every change              | As long as a backup needs them | Yes       |
| Uploaded branding files                                                                                                                                                        | Off the application host | Daily                           | 30 days                        | Yes       |
| `.env` or the host's variables, with the public issuer configuration, `APP_KEY`, applicable `APP_PREVIOUS_KEYS`, `OIDC_TOKEN_ENCRYPTION_KEY` and `PASSKEYS_USER_HANDLE_SECRET` | A sealed secret store    | After every change              | As long as a backup needs them | Yes       |

Keep the secret store apart from the database copy and restrict access to both. Without `APP_KEY` the encrypted columns cannot be read. With `APP_KEY` next to the snapshot, one stolen copy exposes everything.

Take a consistent database snapshot. For SQLite use the SQLite backup command against the live database, or copy it while the service and workers are stopped. Use the database provider's snapshot or dump tool for server databases.

## Restore

1. Start an empty isolated environment with the version of the backup. Keep outbound delivery paused during a restore drill.
2. Restore the secrets with the same values, and the Passport key pair.
3. Restore the database and the uploaded branding files.
4. Run `php artisan optimize:clear`. Do not run `php artisan passport:keys --force` or `php artisan signaculum:rotate-signing-key`: they replace the keys you have just restored.
5. Verify `GET /health/ready`, discovery, the expected JWKS and a test client's authorization, refresh and logout.
6. Compare the restored version and backup timestamp with the recovery target before serving traffic.

## Restore drills

| Date       | Version                | Result                                                                                                                                                   | Time to restore |
| ---------- | ---------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------- |
| 2026-12-06 | Pre-RC workspace build | Isolated SQLite snapshot restored. The instance setting, encrypted setup state and original signing key were readable. Audit and settings checks passed. | 3 seconds       |
