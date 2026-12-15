# 0010 Stabilise the OIDC wire contract

## Status

Accepted

## Date

2026-12-15

## Context

Excubia and other relying parties consume the Signaculum OIDC profile and upgrade on their own schedules. The existing profile documents a transition from the legacy `scopes` array to the RFC 9068 `scope` string.

## Decision

Freeze the documented claim names, JSON types, and token formats. Evolve the profile through additions. A removal requires at least one minor release of overlap and an announcement in both the changelog and upgrade guide.

## Alternatives considered

Changing the documented profile at each release would let a provider upgrade break clients before their operators can update them.

## Consequences

The legacy access-token `scopes` array stays available during the overlap. New optional claims such as `picture` can ship without a client migration.

With `max_age=0`, `auth_time` records when interactive authentication completed. The authorization redirect, consent, and token exchange can put that timestamp several seconds before the response. Relying parties must allow clock leeway when validating freshness. `qiick/laravel-oidc` allows 60 seconds by default. [OIDC Core §3.1.2.1](https://openid.net/specs/openid-connect-core-1_0.html#AuthRequest)

## Links

- [OIDC profile stability policy](../oidc-profile.md#stability)
- [Implementation pull request](https://github.com/qiick-io/signaculum-core/pull/433)
