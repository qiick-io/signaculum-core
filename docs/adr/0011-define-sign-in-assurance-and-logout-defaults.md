# 0011 Define sign-in assurance and logout defaults

## Status

Accepted

## Date

2026-12-15

## Context

Relying parties use `amr` and `acr` when deciding whether to require additional authentication. The shared OIDC client's front-channel logout handler requires the issuer and session ID to identify a local session.

## Decision

Reserve `otp` for Fortify TOTP and recovery-code challenges. Treat email-code sign-in as single factor. Treat a passkey assertion that proves user verification as multi-factor and emit `mfa` alongside `hwk` or `swk`. Append future assurance levels to the published `urn:qiick:loa:pwd` and `urn:qiick:loa:mfa` vocabulary.

Enable front-channel session identifiers on new applications. Keep the saved choice for existing applications and honour an explicit opt-out.

## Alternatives considered

Using `otp` for mail codes conflates mail access with authenticator evidence. Classifying passkeys by their transport alone misses whether the authenticator verified the user. Updating all existing clients could override an administrator's logout setting.

## Consequences

Relying parties receive the existing assurance claims with updated evidence. New front-channel registrations send both values the shared client expects. Operators can enable the flag on existing registrations as needed.

## Links

- [OIDC profile](../oidc-profile.md#amr-rfc-8176)
- [Implementation pull request](https://github.com/qiick-io/signaculum-core/pulls?q=is%3Apr+head%3Afix%2Foidc-assurance-logout-defaults)
