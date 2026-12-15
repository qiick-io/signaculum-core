# 0009 Full IdP programme before first stable

## Status

Accepted

## Date

2026-11-18

## Context

Earlier positioning described Signaculum as a thin OIDC IdP and deferred depth in directory sync, device authorization and related flows. Unreleased code and packages can still ship a complete self-hosted provider without the data-migration constraints of an already-deployed product.

## Decision

Before the first stable release, Signaculum builds the full intended IdP programme rather than a minimal profile: device authorization, LDAP/AD sync, front-channel logout as best-effort secondary (back-channel remains the contract with `laravel-oidc`), dynamic client registration, resource indicators, and the other provider features required for a complete self-hosted IdP. Documentation that said otherwise is updated in the same pull requests that land the features. Front-channel logout stays best-effort because third-party cookies remain unreliable.

## Alternatives considered

- Keep a deliberately thin profile and leave directory and device flows to other products: superseded; self-hosted operators expect a complete IdP.
- Treat front-channel logout as a hard guarantee: rejected; back-channel remains the reliable contract.

## Consequences

Features previously deferred in early positioning can land before 1.0 when implemented and documented. Dynamic client registration and resource indicators also unblock optional Signaculum-backed MCP authorization for apps that choose it.

## Links

- Related: [0006 LDAP lifecycle](0006-ldap-owns-directory-linked-account-lifecycle.md)
- Related: [0001 Provider security profile](0001-enforce-provider-security-profile.md)
- Client contract: [qiick-io/laravel-oidc](https://github.com/qiick-io/laravel-oidc)
