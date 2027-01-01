<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/assets/header-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset=".github/assets/header-light.svg">
    <img alt="Signaculum: Self-hosted OIDC identity provider built on Laravel" src=".github/assets/header-light.svg" width="100%">
  </picture>
</p>

# Signaculum

[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/qiick-io/signaculum-core/badge)](https://scorecard.dev/viewer/?uri=github.com/qiick-io/signaculum-core)

PHPStan at `max` runs as an advisory check for PHP alongside the existing PHP quality gate. CodeQL covers GitHub Actions and JavaScript/TypeScript.

[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](./LICENSE)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-777BB4?logo=php&logoColor=white)](./composer.json)
[![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white)](./composer.json)
[![GitHub release](https://img.shields.io/github/v/release/qiick-io/signaculum-core?include_prereleases)](https://github.com/qiick-io/signaculum-core/releases)

See [CHANGELOG.md](./CHANGELOG.md). The working version lives in `composer.json` and `package.json`.

> **Status:** first public beta. Fine for evaluation and wiring qiick apps; not a hardened production IdP. An external security review is planned before **1.0.0**.

**Signaculum** is the optional, open-source, self-hosted **OpenID Connect identity provider** of the [qiick](https://qiick.io) suite. It gives qiick apps such as Externa and Excubia App single sign-on with organisations and roles, and it is the identity layer of qiick Cloud.

Every qiick app keeps working standalone with local login. Signaculum is one standard IdP among others (Keycloak, Zitadel, Authentik, Entra ID, …). On the app side, the generic client [`qiick/laravel-oidc`](https://github.com/qiick-io/laravel-oidc) works with any of them.

|              |                                                                                                                                                                           |
| ------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Install**  | Git clone or Docker until Packagist publishes the package · [Install](./docs/install.md) · [Upgrade](./docs/upgrade.md)                                                   |
| **OIDC**     | [Protocol profile](./docs/oidc-profile.md) · [Clients](./docs/clients.md) · [Organisations](./docs/organisations.md) · [Keys & backup](./docs/key-rotation-and-backup.md) |
| **Security** | [SECURITY.md](./SECURITY.md) · [Password policy](./docs/password-policy.md) · [LDAP sync](./docs/ldap.md)                                                                 |
| **Issues**   | [GitHub Issues](https://github.com/qiick-io/signaculum-core/issues)                                                                                                       |

## What you get

- Local accounts: email and password, TOTP two-factor, passkeys, email verification, optional passwordless email one-time code (off by default)
- NIST SP 800-63B-4 password policy (15 characters, no composition rules, common-password blocklist) and Argon2id hashing; optional Have I Been Pwned check (off by default) — [Password policy](./docs/password-policy.md)
- Organisations with members and roles `owner`, `admin`, `member`, `billing` (multi-role; never zero owners); optional per-organisation MFA enrolment gate and branding
- OpenID Connect on Laravel Passport: authorization code + **PKCE S256** (required), RS256 `id_token`, discovery, JWKS with rotation, userinfo, RP-initiated, back-channel and front-channel logout, token revocation and introspection, optional client credentials
- Scopes `openid`, `profile`, `email`, `qiick.orgs` (`orgs` claim), plus `amr` / `acr` for MFA signalling
- Admin UI for users, OIDC applications, activity log, email templates, API keys and instance settings
- Admin REST API (`/api/v1`) with scoped Bearer API keys and OpenAPI — [Admin API](./docs/admin-api.md)
- Outbound signed webhooks for domain events (SSRF-guarded delivery URLs) — [Webhooks](./docs/webhooks.md)
- Optional read-only LDAP / Active Directory user sync (TLS required by default) — [LDAP](./docs/ldap.md); settings UI is a follow-up
- Tested against the OpenID Foundation conformance suite (Basic, Config, RP-initiated, back-channel and front-channel logout OP plans) — [Conformance](./docs/conformance/openid.md)
- Self-registration **off by default** (closed IdP); instance admins enable it under Settings → Authentication & security

Not in v1: SAML, SCIM, IdP-initiated login, dynamic client registration, social logins.

Password rules follow the shared NIST SP 800-63B-4 policy, shown under Settings → Authentication & security. Rejecting passwords found in known breaches is **off by default** and documented in [docs/password-policy.md](./docs/password-policy.md) (k-anonymity check against Have I Been Pwned when enabled).

## Requirements

| Requirement      | Notes                                                                                                              |
| ---------------- | ------------------------------------------------------------------------------------------------------------------ |
| **PHP 8.4+**     | `.php-version` / `composer.json`; `ext-ldap` when using LDAP sync                                                  |
| **Composer 2**   |                                                                                                                    |
| **Node.js 26**   | `.nvmrc`                                                                                                           |
| **Database**     | SQLite (default); MySQL 8 or PostgreSQL 17 supported                                                               |
| **Queue worker** | Required for outbound webhooks, email (verification, reset, invitations, email-code login) and back-channel logout |

## Quick start

Packagist does not publish `qiick/signaculum-core` yet. Until it does, clone the repository or use Docker. When Packagist has the package:

```bash
composer create-project --no-dev qiick/signaculum-core my-signaculum
cd my-signaculum
nvm use
php artisan signaculum:install
php artisan signaculum:setup-link
```

`create-project` copies `.env` and generates `APP_KEY`. The local installer migrates and prepares keys and permissions. Configure a delivery mailer, then open the link printed by `signaculum:setup-link` within one hour to create your organisation and first owner. Verify the owner's email while signed in to finish setup.

> **Install only — not the update channel.** After the first tree exists, put the new code in place and run `php artisan signaculum:upgrade`. Do not run `create-project` again. Details: [Upgrade](./docs/upgrade.md).

Non-interactive: `php artisan signaculum:install --no-interaction --force`.

Run a queue worker in every environment that sends mail or webhooks (`php artisan queue:work`, or `composer run dev` locally).

### Docker

Follow the [Docker Compose quick start](./docs/install.md#docker-compose-quick-start) to configure the container and open a first-run link.

GHCR images (`ghcr.io/qiick-io/signaculum-core`) publish on `v*` tags after the maintainer releases.

### Connect an app

1. Admin → Applications: create a confidential (or public) client, copy the secret once, register redirect / post-logout / back-channel URIs — [Clients](./docs/clients.md).
2. On the Laravel app:

```bash
composer require 'qiick/laravel-oidc:^1.0@rc' 'qiick/laravel-outbound:^1.0@rc'
php artisan oidc:configure --issuer=https://your-signaculum.example --client-id=... --client-secret=...
```

Add scope `qiick.orgs` when the app needs organisation roles. Protocol details: [OIDC profile](./docs/oidc-profile.md).

## Development

```bash
composer setup
composer test                                    # Pint, PHPStan, Pest
npm run lint && npm run types && npm run build
```

Local site: [Laravel Herd](https://herd.laravel.com) at `https://signaculum-core.test`. See [CONTRIBUTING.md](./CONTRIBUTING.md).

### Required checks (maintainer)

The list the maintainer sets on `develop` and `main` is in [docs/required-checks.md](./docs/required-checks.md) (`ci`, `oidc-conformance`, `pr-title / commitlint`, `app-ui-drift / standards`, `php-quality / php-quality`, `ui-quality / ui-quality`, `migrations-frozen / migrations-frozen`, `distribution-smoke / smoke`).

## Docs

- [Install](docs/install.md) · [Upgrade](docs/upgrade.md)
- [OIDC profile](docs/oidc-profile.md) — implemented wire contract
- [OIDC conformance](docs/conformance/openid.md) — OpenID Foundation suite in CI and locally ([`conformance/`](conformance/README.md))
- [OIDC clients](docs/clients.md) · [Organisations](docs/organisations.md) · [Key rotation and backup](docs/key-rotation-and-backup.md)
- [Admin REST API](docs/admin-api.md) — Bearer API keys, scopes, OpenAPI at `/api/v1/openapi.json`
- [Outbound webhooks](docs/webhooks.md) — signed domain events with SSRF guard
- [Activity log](docs/activity-log.md) — retention settings, daily purge and cache store requirement
- [Password policy](docs/password-policy.md) — NIST policy, Argon2id and optional HIBP k-anonymity check
- [Competitive parity](docs/COMPETITIVE-PARITY.md) — Signaculum vs common IdPs for beta scoping
- [Required checks](docs/required-checks.md) — branch-protection job names for the maintainer

## License

MIT — see [LICENSE](./LICENSE).
