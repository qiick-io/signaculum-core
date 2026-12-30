# Signaculum product and OIDC rules

Read before editing the OIDC or OAuth wire contract, claims, keys, logout, administration, migrations, or the product stack.

Signaculum is the optional, open-source (MIT), self-hosted **OpenID Connect identity provider** of the qiick suite. It gives qiick apps (Externa, Excubia App, …) single sign-on, and it is the identity layer of qiick Cloud (`app.qiick.io`). Every qiick app keeps working standalone with local login: Signaculum is one IdP among the standard ones (Keycloak, Zitadel, Entra ID, …).

- **Source of truth:** the accepted design `knowledge/projects/qiick/research/2026-11-05-signaculum-sso-design.md` (protocol profile, claims, scopes, roles, phases). Do not add scope it does not list.
- **Wire contract:** the client side is the generic package `qiick/laravel-oidc` (`qiick-io/laravel-oidc`). Discovery, token response, `id_token` claims, `orgs` claim, scopes and logout are a shared contract. Any change to it needs the maintainer’s approval, and the client must follow.
- **Keep it small.** Use less code and fewer moving parts. No feature, package, service or abstraction the design or an issue does not ask for.
- Display name in the UI is "Signaculum", never "qiick Signaculum". The lockup `qiick | Signaculum` is the logo only.

## Protocol profile (v1)

- Authorization code flow only, **PKCE S256 required for every client** (also confidential). No implicit, hybrid or password grant. `state` is passed through; `nonce` is required for `openid` requests and echoed in the `id_token`.
- `id_token` signed **RS256** (`kid` in the header), keys published at `/.well-known/jwks.json`, rotation with overlap.
- Discovery at `/.well-known/openid-configuration`; issuer = `APP_URL` without a trailing slash.
- Scopes `openid profile email qiick.orgs`; claims `sub`, `email`, `email_verified`, `name`, `given_name`, `family_name`, `preferred_username`, `picture`, `locale`, `amr`, `acr`, `orgs` (`[{ id, slug, roles }]`, roles `owner` / `admin` / `member` / `billing`).
- Person names (OIDC Core 5.1, scope `profile`): emit `given_name` and `family_name` alongside `name` (approved 2026-11-06). The shared client rule lives in `qiick/laravel-oidc` as `PersonNameData`.
- Logout: RP-initiated (`end_session_endpoint`), back-channel, and front-channel (OIDC Front-Channel Logout 1.0; approved for v1.0.0 on 2026-11-17, #65).
- In v1.0.0 (approved by the maintainer on 2026-11-17, #134): PAR (RFC 9126), device authorization (RFC 8628), SAML 2.0 IdP for SP-initiated SSO with `litesaml/lightsaml`, SCIM 2.0 provisioning, a read-only LDAP / AD user source with `directorytree/ldaprecord-laravel` (`ext-ldap`), and upstream IdPs brokered through `qiick/laravel-oidc`. These dependencies are approved; any other still needs the maintainer's OK.
- Dynamic client registration (RFC 7591) is operator-enabled and requires an initial access token. Resource indicators (RFC 8707) are limited to one approved resource per grant. Grants that omit `resource` keep the userinfo audience.
- Not in v1: IdP-initiated login, DPoP, high-availability clustering.
- Living wire contract: `docs/oidc-profile.md` (what is implemented vs still planned).

## Stack (Zero-Snowflake, aligned with `qiick-io/excubia-app`)

- PHP 8.4, Laravel 13, official Laravel React starter kit: Inertia 3, React 19, TypeScript, Tailwind CSS v4, Fortify auth, Wayfinder.
- Laravel Passport 13 for OAuth 2.0 (`league/oauth2-server`); the in-house OIDC layer lives in `app/Oidc` and signs with `lcobucci/jwt`.
- Node 24 (`.nvmrc`), Vite+ (`vp`). SQLite by default for self-hosting; database driver via `.env`.
- Dev: Pest 5 (+ pest-plugin-laravel), Pint (laravel preset), Larastan, `vp check` (lint and format).
- Local site and dev processes run through Laravel Herd (`https://signaculum-core.test`).

## Where the OIDC layer and instance admin live

- `app/Oidc`: league/Passport extension points — `OidcAuthCodeGrant` (PKCE S256 and nonce), `OidcAuthCodeRepository` (stores `nonce` / `auth_time` with the code), `IdTokenResponse` (adds `id_token`). Wired in `AppServiceProvider::configureOpenIdConnect()`. Documented in `tests/Arch/naming-architecture.php`.
- `app/Services`: discovery, JWKS / signing keys, claims shared by id_token and userinfo, pending authorization.
- `routes/oidc.php`: discovery, JWKS, userinfo. Passport registers `/oauth/authorize` and `/oauth/token`.
- Instance administration (settings UI): Spatie roles (`super-admin` / `admin`) via `PermissionEnum`, `signaculum:sync-permissions`, `signaculum:make-admin`, and policies gated on effective permissions. Ordinary end users use the account area only. Spatie teams keep instance role assignments in the reserved platform team. Organisation roles stay on memberships and their live Laravel Access grants.

## Fleet `@qiick/roles-page` registry consumers

The registry item is documented in [roles-and-permissions](https://github.com/qiick-io/app-ui/blob/develop/docs/roles-and-permissions.md#roles-page). Products that ship the shared editable Roles screen wire a local `resources/js/components/admin/roles-page.tsx` (product policy supplies row actions) and mount it from the Access → Roles route. Reference migrations on `develop`:

| Product         | Shared editable Roles screen | Evidence on `develop`                                                                                                                                                                                          |
| --------------- | ---------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| externa-core    | yes                          | [PR #1156](https://github.com/qiick-io/externa-core/pull/1156) (closes [#922](https://github.com/qiick-io/externa-core/issues/922))                                                                            |
| instituta-core  | yes                          | [PR #979](https://github.com/qiick-io/instituta-core/pull/979)                                                                                                                                                 |
| excubia-app     | yes                          | `resources/js/components/admin/roles-page.tsx` and `resources/js/pages/admin/roles/index.tsx` (blueprint from [PR #666](https://github.com/qiick-io/excubia-app/pull/666))                                     |
| signaculum-core | **no** (intentional)         | Read-only catalogues at `resources/js/pages/settings/roles.tsx` and `permissions.tsx`; assignment on organisation membership, Users and Groups. Recorded in `qiick-standards.json` → `divergences.roles-page`. |

Cross-product: only Signaculum keeps this divergence. Externa and Instituta removed their former `roles-page` divergences in the PRs above.

## Implementation rules

- OAuth 2.0 mechanics come from Passport (`league/oauth2-server`). The OIDC layer in `app/Oidc` adds only what OpenID Connect needs on top. Never reimplement what Passport already does. Passport extension points keep their role nouns (`*Grant`, `*Repository`, `*Response`) and are listed in `tests/Arch/naming-architecture.php`.
- PHPDoc cites the spec section (OIDC Core, RFC 7636, …) for every protocol rule.
- Tests: every protocol rule (PKCE, `state`, `nonce`, redirect URI matching, token claims, signatures, logout) has a test that fails when the rule is removed.
- Pre-release: do not edit, rename or delete a migration once it is on `develop`; add a new forward-only migration instead. The shared standards text says "released"; this repo is stricter until `v1.0.0-beta.1`.

## Security

- Signing keys are generated on the server and never committed.
- Redirect URIs match exactly (no prefix or wildcard matching).
- No telemetry.
