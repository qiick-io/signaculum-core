# Secrets

Keep production secrets in the deployment secret store. Restrict key-file and backup access to the application account and restore operators.

| Secret | Production location and purpose | Rotation and effect |
| --- | --- | --- |
| `APP_KEY`, `APP_PREVIOUS_KEYS` | Deployment secret store. Laravel encryption for cookies, database secrets and erasure snapshots. | Generate a new application key and retain the prior key in `APP_PREVIOUS_KEYS`. Re-encrypt package settings with `php artisan settings:reencrypt`. Retain prior keys for any remaining encrypted rows or backups. |
| `OIDC_TOKEN_ENCRYPTION_KEY` | Deployment secret store. Passport's encryption password for authorization codes and refresh tokens. | Replace with `openssl rand -hex 32` during coordinated revocation. Outstanding codes and refresh tokens become unreadable. |
| `PASSKEYS_USER_HANDLE_SECRET` | Deployment secret store. Derives the WebAuthn user handle. | Keep stable across normal rotations. If exposed, replace with `openssl rand -hex 32` and review passkey registrations. New registrations derive a different handle. |
| `storage/oauth-private.key`, `storage/oauth-public.key` | Application storage. Passport access-token signing and verification. | `php artisan passport:keys --force` replaces the pair. Old access tokens stop verifying. |
| `signing_keys.private_key` | Encrypted in the database. Signs ID and logout tokens. | Stage with `php artisan signaculum:rotate-signing-key` on the operator's regular key schedule. See [key rotation](../key-rotation-and-backup.md) for publication and activation. |
| `DB_PASSWORD`, `REDIS_PASSWORD` | Deployment secret store. Database and cache access. | Rotate with the backing service and update all application and worker instances. |
| `MAIL_PASSWORD` | Deployment secret store. SMTP authentication. | Rotate at the mail provider and restart workers after deployment. |
| `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` | Deployment secret store when object storage is configured. | Rotate at the provider, verify reads and writes with the new credential, then revoke the old one. |
| `INITIAL_SUPER_ADMIN_PASSWORD` | Local development seeder only. | Use the first-run browser link in deployments. For a local seeded account, change the password through account settings. |
| LDAP bind password | Encrypted package settings when LDAP is configured. | Rotate at the directory, save the replacement in Signaculum and verify a bind. |
| OIDC client secrets, API keys, webhook signing secrets | Relying party or operator secret store. Signaculum hashes client secrets and API keys and encrypts webhook secrets. | Use the relevant application's admin rotation flow and update the integration. Check the credential's documented overlap and revoke exposed values. |

Use the infrastructure provider's credential schedule for service passwords and rotate any suspected exposure immediately.

## After a leak

1. Revoke the exposed credential or take the signing service out of traffic while replacing it.
2. Invalidate the affected sessions, client credentials or issued tokens as appropriate. For a compromised signing key, remove its `kid` from trusted verification and coordinate with relying parties to purge cached keys.
3. Use the activity log and infrastructure logs to identify use of the credential.
4. Record the impact, recovery and follow-up in the private incident record.
