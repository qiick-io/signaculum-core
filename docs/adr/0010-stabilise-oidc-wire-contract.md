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

## Links

- [OIDC profile stability policy](../oidc-profile.md#stability)
- [Implementation pull request](https://github.com/qiick-io/signaculum-core/pulls?q=is%3Apr+head%3Afix%2Foidc-step-up-stability)
