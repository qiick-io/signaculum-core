# 0013. Adopt shared Passkeys security section

- Status: accepted
- Date: 2026-12-16
- Deciders: the maintainer
- Links: [app-ui ADR 0015](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0015-manage-passkeys-security-section.md), [app-ui#470](https://github.com/qiick-io/app-ui/pull/470)

## Context

Account → Security Passkeys already matched the shared layout (one-line empty state, always-visible name + Add passkey, `id="passkeys"` scroll target). The UI lived in a product-local component. app-ui now ships `@qiick/manage-passkeys`.

## Decision

Install `@qiick/manage-passkeys` and keep a thin Fortify wiring wrapper at `resources/js/components/manage-passkeys.tsx` with `sectionId="passkeys"` and the existing Separator. Do not change WebAuthn options, user verification or step-up.

## Alternatives rejected

- Keep the product-local markup: drifts from the registry after Instituta/Externa/Excubia adopt it.
- Put Fortify hooks in the registry item: rejected in app-ui ADR 0015.

## Consequences

`managePasskeys.*` locale keys are required. `manage-passkeys` and `confirm-destructive-dialog` are listed under `requiredItems`. Delete confirmation uses `ConfirmDestructiveDialog`.
