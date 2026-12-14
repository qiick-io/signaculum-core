# 0001. Enforce the provider security profile

Date: 2026-12-14

## Context

Passport registers scopes across its authorization server. The Laravel MCP service provider adds `mcp:use` when auto-discovered. Signaculum is an OpenID Connect provider and exposes no MCP server.

The provider profile requires S256 PKCE for all authorization-code clients and a nonce for OpenID Connect authorization requests. Earlier configuration allowed deployments to turn either check off and use private destinations for back-channel logout.

## Decision

Disable discovery of both MCP packages and keep the authorization server’s scope list tied to the Signaculum OIDC enum. Require PKCE and nonce in the authorization-code and pushed authorization request handlers. Keep the private back-channel callback exception in the separate conformance entry point. Apply the default Admin API address quota when the configured rate is non-positive.

## Alternatives considered

Keeping environment-controlled exceptions would allow deployment variables or cached values to weaken the provider profile. Registering MCP’s scope and filtering it in a token endpoint would leave the shared Passport registry and other authorization entry points exposed to unrelated scope registration.

## Consequences

Clients must send S256 PKCE for code authorization and a nonce for `openid` requests. Basic OP tests that require nonce-free requests to succeed can fail under this stricter profile. The suite can still reach its private logout callback using its test entry point, which is excluded from production images.

[Implementation and review](https://github.com/qiick-io/signaculum-core/pull/427)
