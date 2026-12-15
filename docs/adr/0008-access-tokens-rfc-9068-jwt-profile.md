# 0008 Access tokens use RFC 9068 JWT profile

## Status

Accepted

## Date

2026-12-10

## Context

Opaque access tokens make audience-restricted resource servers harder to implement consistently across Signaculum and MCP OAuth. Release candidates needed one JWT access-token profile.

## Decision

Signaculum access tokens adopt RFC 9068 before RC. Tokens carry header `typ: at+jwt` and claims `iss`, `aud` (the resource), a public `sub`, `client_id` and `scope`. Resource servers check `typ`, `iss` and `aud`. The same profile applies in `laravel-mcp-oauth`.

## Alternatives considered

- Stay on opaque tokens until after 1.0: rejected; audience checks would keep diverging per resource server.
- Proprietary JWT claim sets without `typ: at+jwt`: rejected; RFC 9068 is the interoperable profile.

## Consequences

Clients and resource servers must validate the JWT access-token type and audience. Documentation and conformance suites cover the claim set. Fleet wording lives in [app-ui 0010](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0010-security-and-release-defaults.md).

## Links

- Fleet defaults: [app-ui 0010](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0010-security-and-release-defaults.md)
- Related: [0001 Provider security profile](0001-enforce-provider-security-profile.md)
