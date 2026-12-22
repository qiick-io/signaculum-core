# Signaculum threat model

Signaculum protects user identities, credentials, authenticator material, browser
sessions, organisation membership, audit records and OAuth grants. The provider
signing keys and the connection between an OAuth grant and its authorizing user
are critical assets.

## Trust boundaries

- Browser sessions authorize account actions. Support staff can inspect an account
  during an audited, time-limited impersonation session. While impersonating, staff
  cannot mutate account or organisation state, manage authenticators, export sensitive
  data or authorize a relying application. Password confirmation and pending consent
  are cleared when switching identities.
- An organisation membership or delegated API key grants access within its own
  organisation. The owner role controls ownership changes and organisation deletion.
  Web and API membership writes use the same domain actions.
- OAuth clients receive tokens through the documented [OIDC profile](oidc-profile.md).
  They are responsible for access control and session handling in their own applications.
- The operator controls the host, deployment configuration, signing keys and backups.
  A compromised host or operator account falls outside these application controls.
