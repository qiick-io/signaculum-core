# Database schema conventions

Signaculum stores dates in UTC and formats them in the viewer's time zone at display time. Product-owned date columns use `DATETIME` equivalents. Organisation tables and columns use the fleet spelling, and application URLs, Admin API organisation selection and branding resolve organisations by UUID. The OIDC `orgs` claim still includes `id`, `slug` and `roles`. The Admin API retains `/api/v1/organizations`, its `organizations:*` scopes and the membership field `organization_id`. The documented webhook event `organization.membership_changed` retains its event and payload field names.

Upstream tables keep their framework and package column contracts. The exemptions cover Passport's `oauth_clients`, `oauth_auth_codes`, `oauth_access_tokens`, `oauth_refresh_tokens` and `oauth_device_codes`; Spatie's role, permission and assignment tables; and Laravel and Fortify's `cache`, `cache_locks`, `sessions`, `password_reset_tokens`, `jobs`, `job_batches`, `failed_jobs`, `notifications` and `passkeys`. Passkey credential IDs use case-exact storage for WebAuthn comparisons.

The fleet audit and settings packages own `activity_log`, `settings` and `settings_write_locks`. Their migrations run on a fresh pre-RC database. Audit rows carry a public UUID, format version and an optional correlation ID. LDAP bind credentials and first-run link state are package-managed secrets.

The settings unique key includes a generated organisation discriminator. This allows per-organisation settings for the same user and still rejects duplicate instance settings. The older four-column fleet check is declared in `qiick-standards.json`.
