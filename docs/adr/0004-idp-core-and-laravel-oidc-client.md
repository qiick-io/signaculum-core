# 0004 IdP in signaculum-core; clients use laravel-oidc

## Status

Accepted

## Date

2026-11-05

## Context

qiick needed a self-hosted OpenID Connect provider and a reusable relying-party client. Putting both in one repository would couple IdP releases to every product that only needs to sign users in.

## Decision

The identity provider lives in `qiick-io/signaculum-core`. The generic OIDC client for Laravel apps is the separate package `qiick/laravel-oidc` (`qiick-io/laravel-oidc`). Products depend on the client package; they do not embed a private copy of the IdP. The client's public materials stay under the shared qiick branding so the package remains provider-neutral.

## Alternatives considered

- Ship a Signaculum-branded client package: rejected; relying parties should stay provider-neutral.
- Keep the client inside each product: rejected; see [app-ui 0004](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0004-one-oidc-client-package.md).

## Consequences

IdP features and security profile changes release from this repository. Client bug fixes release once from `laravel-oidc` and reach every product on the next pin bump.

## Links

- Client package: [qiick-io/laravel-oidc](https://github.com/qiick-io/laravel-oidc)
- Fleet client decision: [app-ui 0004](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0004-one-oidc-client-package.md)
- Related: [0001 Provider security profile](0001-enforce-provider-security-profile.md)
