# 0015 Adopt admin UI interaction rules

## Status

Accepted

## Date

2026-12-16

## Context

App-ui [ADR 0021](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0021-align-admin-ui-interactions.md) and PR [#474](https://github.com/qiick-io/app-ui/pull/474) codified fleet admin interaction rules for navigation, forms, destructive confirmation and Settings feedback. Signaculum already shipped themed outline actions (#440), organisation row navigation (#441), and has open work for slug autofill (#439) and API key date picker copy (#442).

## Decision

Adopt the remaining Signaculum gaps from the phase-2 brief:

- Settings pages link the parent crumb to Account → Profile.
- Users drawer uses `FormFooterActions` with Create user / Save user.
- Organisation create shows a required-field hint and Name `*`.
- Group force delete requires typing the group name; bulk permanent delete requires a localized phrase with the count.
- Destructive dialogs stay open while pending and on failure; typed input clears on close.
- Inertia toast flashes carry a per-delivery id so identical messages from separate operations both announce.

## Alternatives rejected

- Defer Settings crumbs until a shell rewrite: crumbs are a one-line parent link and match externa.
- Keep bare Create/Save on Users: submit labels must name the object (theme.md).
- Soft-confirm force delete without typing: ADR 0021 / destructive-actions.md require the name or bulk phrase.

## Consequences

Products share one confirmation and Settings breadcrumb contract. Slug autofill, themed section actions and API key date-picker copy stay on their existing PRs. Permissions and authorization behaviour are unchanged.

## Links

- [App UI #474](https://github.com/qiick-io/app-ui/pull/474)
- [ADR 0021](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0021-align-admin-ui-interactions.md)
- [Signaculum #443](https://github.com/qiick-io/signaculum-core/pull/443)
- Team Leader item `task_abcc3a83c9a8`
