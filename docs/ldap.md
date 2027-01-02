# LDAP / Active Directory (read-only sync)

Signaculum can synchronise users from an LDAP directory or Active Directory into
local IdP accounts. The connector is **read-only**: Signaculum never writes back
to the directory. Settings UI lands in a follow-up issue; storage, sync job and
`signaculum:ldap-sync` ship here (#77).

Library: [`directorytree/ldaprecord-laravel`](https://ldaprecord.com/docs/laravel/v4)
`^4` with PHP `ext-ldap`.

## What is stored

Instance settings key `ldap` (JSON in `settings`):

| Field                   | Default                                                | Notes                                                        |
| ----------------------- | ------------------------------------------------------ | ------------------------------------------------------------ |
| `enabled`               | `false`                                                | Sync no-ops until enabled                                    |
| `hosts`                 | `[]`                                                   | One or more hostnames / IPs                                  |
| `port`                  | `636`                                                  | `636` for LDAPS, `389` for StartTLS                          |
| `encryption`            | `tls`                                                  | `tls` (LDAPS), `starttls`, or `none` (refused while enabled) |
| `bind_dn`               | `''`                                                   | Service account DN                                           |
| `bind_password`         | `null`                                                 | Laravel `Crypt` ciphertext; never returned to UI/API         |
| `base_dn`               | `''`                                                   | Search base                                                  |
| `user_filter`           | `(objectClass=person)`                                 | Extra LDAP filter (simple `(attr=value)` preferred)          |
| Attribute map           | mail / givenName / sn / displayName / uid / objectGUID | Configurable                                                 |
| `sync_interval_minutes` | `60`                                                   | Scheduler interval                                           |
| `last_synced_at`        | `null`                                                 | ISO-8601 after a successful run                              |

TLS (LDAPS) or StartTLS is **required by default**. Enabling the connector with
`encryption=none` is rejected.

## Sync behaviour

1. Bind with the service account (when configured).
2. Search under `base_dn` with the user filter. Sync requests up to 200 entries per page and
   requires the directory to support the critical [Simple Paged Results control](https://datatracker.ietf.org/doc/html/rfc2696)
   (OID `1.2.840.113556.1.4.319`).
3. For each entry with a stable GUID (`objectGUID` / `entryUUID` / configured attribute)
   and a valid `mail`:
    - **Create** a local user linked by `users.ldap_guid` with **no local password**
      (`password` null; bind-on-login only).
    - **Update** name / email / DN when already linked (and clear any leftover local password).
    - **Disabled in AD** (`userAccountControl` ACCOUNTDISABLE bit `0x2`) → keep / create
      the local user **inactive**, even when the entry still matches the filter (#187).
    - **Conflict**: a local account already owns that email and is not LDAP-linked →
      skip and write an activity-log `ldap_sync_conflict` (never overwrite).
4. After the final page succeeds, LDAP-linked users missing from the completed scan are
   **deactivated** (`is_active=false`). Their accounts remain in Signaculum and the usual
   deactivation path revokes tokens and sessions.

Enable the paged-results control on the directory for the sync service account. If the
directory rejects the control or returns a failed or incomplete page, the sync fails,
skips the missing-user check, and retains the previous successful `last_synced_at` value.
Updates already processed from successful pages remain applied. Requiring a complete scan
prevents server search size limits from making later entries appear missing.

Activity log also records `ldap_sync_completed` with create/update/deactivate/conflict
counts. Bind passwords never appear in logs, activity properties, or `forEdit()`
payloads (`has_bind_password` boolean only).

## Commands and schedule

```bash
php artisan signaculum:ldap-sync
```

The scheduler dispatches `SyncLdapUsersJob` every minute; the job returns early when
LDAP is disabled or the sync interval since `last_synced_at` has not elapsed.

`TestLdapConnectionAction` probes bind/connectivity for the future settings UI (#78).

## Bind-on-login

LDAP-sourced users (`ldap_guid` set) authenticate **only** by binding to the directory
with their `ldap_dn` and the submitted password (Fortify `authenticateUsing`, #187). The
local password hash is never consulted. Password reset, “set password”, email login codes,
and passkey **login** (first factor) are refused with a clear message that the directory
manages sign-in. Passkey **confirm** (already signed in) remains available as a second
factor after a successful bind. Fortify password confirmation also binds to the directory.

If the directory is unreachable at login, LDAP users are refused (fail closed) with a
distinct message. Local non-LDAP users and the instance’s break-glass local admin keep
working. Organisation MFA requirements still apply after a successful bind.

## Operations

- Requires `ext-ldap` on the PHP runtime (Herd / Docker image).
- Rotate the bind password from instance settings when the UI exists; empty password
  on save keeps the existing ciphertext.
- Test without a real server: LdapRecord `DirectoryEmulator` (see `tests/Feature/Ldap`).
