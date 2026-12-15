# 0007 Local users are IdP subjects

## Status

Accepted

## Date

2026-11-22

## Context

Fleet schema expects an external `user_identities` table for SSO logins into relying-party apps. Signaculum is the identity provider: its users are local, and `users.subject` is both the public id and the OIDC `sub`.

## Decision

Signaculum is exempt from the external identities table requirement. Users are stored locally; `subject` is the public identifier and the OIDC subject claim. Upstream IdP brokering, when enabled, is modelled as provider-specific configuration rather than treating Signaculum users as foreign identities of another home IdP.

## Alternatives considered

- Add `user_identities` for symmetry with relying parties: rejected; it duplicates `subject` and confuses which system is authoritative.
- Use a separate public id column beside `subject`: rejected while unreleased; one UUID column is enough.

## Consequences

Conformance check C3 is a declared divergence for this repository. Relying parties continue to use `user_identities` via `laravel-oidc`.

## Links

- Related: [0002 Separate upstream OIDC configuration](0002-separate-upstream-oidc-configuration.md)
- Fleet schema: [app-ui 0005](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0005-fleet-core-schema.md)
