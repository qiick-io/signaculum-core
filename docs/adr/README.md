# Architecture Decision Records

Product-specific decisions for Signaculum Core (OIDC provider, keys, sessions and step-up adoption). Fleet-wide decisions live once in [`qiick-io/app-ui` `docs/adr/`](https://github.com/qiick-io/app-ui/tree/develop/docs/adr) and are linked from here when useful, not copied.

Format: [MADR-light](https://github.com/adr/madr/blob/main/docs/madr-light/template.md).

## Index

| #    | Title                                            | Date       | Status   |
| ---- | ------------------------------------------------ | ---------- | -------- |
| 0001 | Enforce the provider security profile            | 2026-12-14 | Accepted |
| 0002 | Separate upstream OIDC configuration             | 2026-12-14 | Accepted |
| 0003 | Send HSTS on production HTTPS                    | 2026-12-15 | Accepted |
| 0004 | IdP in signaculum-core; clients use laravel-oidc | 2026-11-05 | Accepted |
| 0005 | Instance service principal for Admin API keys    | 2026-11-22 | Accepted |
| 0006 | LDAP owns lifecycle of directory-linked accounts | 2026-11-22 | Accepted |
| 0007 | Local users are IdP subjects                     | 2026-11-22 | Accepted |
| 0008 | Access tokens use RFC 9068 JWT profile           | 2026-12-10 | Accepted |
| 0009 | Full IdP programme before first stable           | 2026-11-18 | Accepted |
| 0010 | Stabilise the OIDC wire contract                 | 2026-12-15 | Accepted |
| 0011 | Define sign-in assurance and logout defaults     | 2026-12-15 | Accepted |
| 0012 | Laravel Boost fleet agent tooling standard       | 2026-12-16 | Accepted |
| 0013 | Adopt shared Passkeys security section           | 2026-12-16 | Accepted |
| 0014 | Adopt themed outline form actions                | 2026-12-15 | Accepted |
| 0015 | Organisation list navigation                     | 2026-12-16 | Accepted |
| 0016 | Adopt admin UI interaction rules                 | 2026-12-16 | Accepted |

## Fleet decisions implemented here

- [Auth contract](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0003-auth-contract-oidc-local-authorization.md)
- [OIDC client package](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0004-one-oidc-client-package.md)
- [Fleet core schema](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0005-fleet-core-schema.md)
- [Security and release defaults](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0010-security-and-release-defaults.md)
- [Step-up confirmation](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0009-step-up-confirmation-standard.md)
- [HSTS fleet rule](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0001-hsts-one-year-without-preload.md)

Sibling product indexes: [externa-core](https://github.com/qiick-io/externa-core/tree/develop/docs/adr), [excubia-app](https://github.com/qiick-io/excubia-app/tree/develop/docs/adr), [instituta-core](https://github.com/qiick-io/instituta-core/tree/develop/docs/adr).

## How to add a new ADR

1. Add `NNNN-kebab-title.md` with the next number.
2. Use Status, Date, Context, Decision, Alternatives considered, Consequences, Links.
3. Keep the record to one screen; link fleet ADRs in app-ui instead of restating them.
4. Update this index.
