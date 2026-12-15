# 0005 Instance service principal for Admin API keys

## Status

Accepted

## Date

2026-11-22

## Context

The fleet rule requires `principals.organisation_id` NOT NULL in multi-tenant products. Signaculum also exposes an instance Admin API for users, organisations, memberships and OIDC applications across the whole IdP. Those keys cannot belong to a single organisation.

## Decision

Human principals are one per membership, unique on organisation and user; no principal is created in `User::booted`. The only instance principal type is `instance_service`, reserved for the Admin API. Its `organisation_id` is NULL, enforced by a database constraint and tested on supported engines. Its keys carry only instance scopes and never access APIs inside an organisation. An instance admin creates it from the console, with `created_by` distinct from the owner.

## Alternatives considered

- A separate table for instance keys: rejected; it would duplicate `qiick/laravel-api-keys`.
- Removing instance keys: rejected; global IdP provisioning would be lost.
- Creating a user principal with null organisation for every user: rejected; it violates the fleet organisation rule for humans.

## Consequences

Conformance check C2 stays NOT NULL with a declared exception only for `instance_service`. No other product inherits this exception without its own decision.

## Links

- Fleet principals rule: [app-ui 0005](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0005-fleet-core-schema.md)
- Admin API docs in this repository: `docs/admin-api.md`
