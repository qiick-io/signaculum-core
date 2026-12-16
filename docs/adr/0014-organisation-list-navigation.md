# 0014 Organisation list navigation

## Status

Accepted

## Date

2026-12-16

## Context

Only the organisation name opened Members, and editing required navigation through an organisation’s views.

## Decision

Open Members from the organisation row. Offer Edit in the row actions menu for organisations the actor may manage. Link the Organisations list through the breadcrumb.

## Alternatives considered

Open Settings from the row. That would make the member list less discoverable and send members to settings they cannot change.

## Consequences

The list derives the edit action from the same management perimeter used by the organisation update policy.

## Links

- [Fleet decision and implementation](https://github.com/qiick-io/app-ui/pull/473)
- [Product implementation](https://github.com/qiick-io/signaculum-core/pulls?q=is%3Apr+head%3Afix%2Flist-page-row-navigation)
