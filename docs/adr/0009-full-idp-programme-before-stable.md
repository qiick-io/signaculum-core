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

Features previously deferred in early positioning can land before 1.0 when implemented and documented. Dynamic client registration and resource indicators also support optional Signaculum-backed MCP authorization for apps that choose it.

## 2026-12-15 registration and resource decision

Enable RFC 7591 dynamic registration only when the operator opts in and provisions an initial access token. Apply the existing redirect-URI policy and authorization-code safeguards. Limit registration requests per address. Open registration would give any caller the ability to create an application on an instance. Keep a non-secret registration origin fingerprint on each dynamically registered client. The admin list and API can filter by that fingerprint, so operators can revoke the affected clients after rotating the credential.

For RFC 8707, let the operator allowlist exact resource URLs and bind one resource per grant through code redemption and refresh. Arbitrary targets would extend where a token can be used without the operator's approval. A grant that begins without a resource indicator keeps the userinfo audience. [OIDC profile](../oidc-profile.md#resource-indicators) · [Implementation pull request](https://github.com/qiick-io/signaculum-core/pulls?q=is%3Apr+head%3Afeat%2F59-oidc-registration-resources)

## Links

- Related: [0006 LDAP lifecycle](0006-ldap-owns-directory-linked-account-lifecycle.md)
- Related: [0001 Provider security profile](0001-enforce-provider-security-profile.md)
- Client contract: [qiick-io/laravel-oidc](https://github.com/qiick-io/laravel-oidc)
