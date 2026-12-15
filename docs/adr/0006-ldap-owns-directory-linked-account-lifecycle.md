# 0006 LDAP owns lifecycle of directory-linked accounts

## Status

Accepted

## Date

2026-11-22

## Context

When an LDAP-linked user could delete their own Signaculum account, the next directory sync restored them as active. Relying parties then saw a delete followed by an update for the same subject.

## Decision

An account linked to LDAP cannot delete itself in Signaculum. The directory owns the lifecycle of those accounts: disable or delete happens in LDAP. Self-deletion is refused with a clear message. LDAP sync never restores a soft-deleted user.

## Alternatives considered

- Allow self-deletion and treat the next sync as recreate: rejected; it confused relying parties and undid the user's intent inconsistently.
- Disable sync for soft-deleted users without blocking self-deletion: rejected; the account would remain half-removed until an admin intervened.

## Consequences

Operators manage LDAP-linked leavers in the directory. Local-only accounts keep normal self-service deletion subject to step-up rules.

## Links

- Related: [0007 Local users are IdP subjects](0007-local-users-are-idp-subjects.md)
- Fleet step-up: [app-ui 0009](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0009-step-up-confirmation-standard.md)
