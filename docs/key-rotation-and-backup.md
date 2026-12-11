# Key rotation and backup

Back up the database, the Passport key files and the deployment secrets together. Restore the same issuer URL and key material to preserve token verification and passkey handles.

## OIDC signing keys

Signaculum signs ID and logout tokens with RS256 by default (3072-bit RSA). It also supports ES256 (P-256). Each key stores its algorithm and an RFC 7638 SHA-256 JWK thumbprint as its `kid`. Operators should confirm their relying parties support ES256 before switching. Access tokens (RFC 9068) are signed RS256 with the Passport key pair, whose public half the JWKS publishes under its own `kid`. Most relying parties use introspection or userinfo.

1. To switch algorithms, set `OIDC_SIGNING_ALGORITHM` to `RS256` or `ES256` and refresh the deployed configuration.
2. Run `php artisan signaculum:rotate-signing-key`. The first key activates immediately. Subsequent keys appear in the JWKS and discovery one hour before they can sign. Only one successor is staged at a time.
3. At the reported activation time, the next token issuance or manual rotation activates the staged key. The previous private key is cleared. Its public key stays in the JWKS for `OIDC_SIGNING_KEY_OVERLAP_HOURS` (24 by default), then remains in the database to verify older logout hints. If the staged key is unreadable, token issuance continues with the active key and the rotation command reports the error.

Keep the overlap longer than the ID-token lifetime, logout-token lifetime and clock skew. The JWKS caches for 300 seconds and discovery for one hour. Unknown or invalid key formats are excluded from the JWKS. The schema allows larger keys and algorithm identifiers, but future algorithms need JOSE and relying-party support.

Regular signing-key rotation leaves refresh tokens usable. For compromise response, follow the [incident runbook](./runbooks/incident.md).

## Application and Passport material

- Set a new `APP_KEY` and move the previous value into `APP_PREVIOUS_KEYS`. Keep previous keys until every retained encrypted value and backup that needs them is accounted for. Run `php artisan settings:reencrypt` to re-encrypt package-managed secrets. Laravel still needs the old key for older encrypted columns and cookies.
- `OIDC_TOKEN_ENCRYPTION_KEY` independently encrypts Passport authorization codes and refresh tokens. It is stable across `APP_KEY` rotation. Replacing it invalidates issued refresh tokens and outstanding codes.
- `PASSKEYS_USER_HANDLE_SECRET` independently derives WebAuthn user handles. Keep it stable. Replacing it changes the handle used for new registrations.
- Replace `storage/oauth-private.key` and `storage/oauth-public.key` with `php artisan passport:keys --force` when needed. Existing access tokens signed by the old key stop verifying, including as revocation handles: after a rotation, clients revoke a grant by presenting its refresh token, which stays valid and revocable. If the public file is missing or broken, the JWKS still serves the ID token keys and the fault is reported to the error log; the installer and the Docker entrypoint generate a pair only when the private file is missing. A present private key is never rotated by them: when only `oauth-public.key` is lost (and `PASSPORT_PUBLIC_KEY` is not set), they derive it from the private key with mode `0660` (as `passport:keys` writes it; Passport refuses a world-readable key file), so issued tokens and the published `kid` stay valid. The Docker entrypoint then gives both key files to `www-data`, the PHP-FPM user. Rotation stays a deliberate `passport:keys --force`.

See the [secrets inventory](./runbooks/secrets.md) and [backup and restore procedures](./runbooks/backup.md).
