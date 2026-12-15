# 0002. Separate the upstream OIDC client from the provider

Date: 2026-12-15

## Context

Signaculum publishes its provider issuer to OAuth and OIDC clients. The upstream OIDC client package needs a separate issuer for the external provider it trusts. Both originally used the Laravel `oidc.issuer` key, and the package's configuration command can write upstream credentials to the same environment variable that sets Signaculum's public identifier.

## Decision

Keep `OIDC_ISSUER` as the operator's provider identifier and read it through `oidc.provider_issuer`. Reserve `oidc.issuer` for the upstream client. Refuse `oidc:configure --write-env`. Bind the client package to audited instance settings and add its linked identity and logout revocation tables. Keep the upstream routes disabled until the broker supplies account-linking policy and operator configuration.

## Alternatives considered

Sharing the issuer key would send Signaculum's own issuer to the client package, or change the issuer its relying parties already trust. Renaming `OIDC_ISSUER` would force operators to change their deployment configuration and could change an issuer that previously differed from `APP_URL`.

## Consequences

Existing clients continue to see the same issuer. The tables and data lifecycle hooks are available for the [upstream IdP broker](https://github.com/qiick-io/signaculum-core/issues/70). Existing databases apply the schema changes with `signaculum:upgrade`.

[Implementation and review](https://github.com/qiick-io/signaculum-core/pull/429) · [Package release](https://github.com/qiick-io/laravel-oidc/releases/tag/v1.0.0-rc.2)
