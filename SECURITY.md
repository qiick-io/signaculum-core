# Security Policy

## Supported versions

| Version                            | Supported                                                  | Supported until                             |
| ---------------------------------- | ---------------------------------------------------------- | ------------------------------------------- |
| `1.x`, latest minor (from `1.0.0`) | Yes, as a patch release                                    | 6 months after the next major version ships |
| `1.0.0-beta.x`                     | Security fixes on the latest beta tag only                 | 1.0.0                                       |
| `< 1.0.0-beta.1`                   | No — pre-tag `develop` snapshots are not a support channel | Ended                                       |

One major line supports several Laravel versions for as long as that is easy. Signaculum 1.x runs on Laravel 13 today, and Laravel 14 is added in a minor release when it ships. When keeping the oldest Laravel version becomes a burden, a new major version requires a newer one. There are never two full lines.

The current major version gets every fix. When the next one ships, the previous major version gets security fixes only, for 6 months and never past the end of [security support](https://laravel.com/docs/releases#support-policy) of the newest Laravel version it supports. The table then gives that end as a calendar date, which is never moved to an earlier day.

The current 1.0.0 beta is a **beta** identity provider: suitable for evaluation and qiick-suite integration testing, **not** a substitute for a production IdP hardening review. An **external security review is planned before 1.0.0**, not for this beta.

## Reporting a vulnerability

Please do **not** open a public issue.

Use GitHub's private vulnerability reporting (“Report a vulnerability” on the Security tab of [`qiick-io/signaculum-core`](https://github.com/qiick-io/signaculum-core/security)). We aim to acknowledge reports within **72 hours**.

Signaculum is an identity provider. Flaws in token signing, PKCE, redirect URI matching, nonce handling, session or logout handling, JWKS / key storage, or client-secret handling are treated as **critical**.

Signaculum has **no telemetry**. The optional “reject breached passwords” setting (off by default) is the only built-in outbound check related to credentials: it sends a SHA-1 hash **prefix** to Have I Been Pwned’s k-anonymity API when enabled. See [docs/password-policy.md](./docs/password-policy.md). Outbound webhook delivery URLs are SSRF-validated before request (see [docs/webhooks.md](./docs/webhooks.md)).

## Security updates

From 1.0.0, a security fix ships free of charge as a separate release: a patch of the latest minor, without new features, with a `Security` entry in the [changelog](CHANGELOG.md). A previous major version that is still supported gets the same fix as a patch. Each fix is published in a GitHub security advisory with a CVE ID, requested before the advisory is published. To hear of a fix on the day it ships, watch the releases and security advisories of this repository.

## Hardening expectations (operators)

- Signaculum always requires S256 PKCE for authorization-code requests and a nonce for requests with the `openid` scope in production. Remove the retired `OIDC_REQUIRE_PKCE` and `OIDC_REQUIRE_NONCE` variables from deployments. See the [deployment checklist](./docs/runbooks/deploy.md#laravel-cloud-variables-to-remove).
- Serve the issuer over HTTPS; set `APP_URL` / `OIDC_ISSUER` without a trailing slash and keep them stable.
- Back up `APP_KEY`, Passport keys and the database — see [Key rotation and backup](./docs/key-rotation-and-backup.md).
- Register redirect and post-logout URIs with exact match only; never wildcards.
