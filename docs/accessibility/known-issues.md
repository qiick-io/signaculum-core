# Known accessibility issues

Gaps found during the VPAT® 2.5 INT Accessibility Conformance Report for Signaculum 1.0.0-beta.1 (audit of 4 December 2026 on `develop` at `2daf5f8a`), updated after the remediation pass that closed KI-01–KI-05. Severity: **Critical** (blocks primary task for AT or keyboard users), **Serious** (major barrier on a common path), **Moderate** (workaround exists or limited surface), **Low** (edge / preference gap).

See [acr-vpat-int.md](./acr-vpat-int.md) for the full conformance report. Do not treat a green axe pass on shell routes as coverage of every OIDC interstitial.

| ID    | Severity | Where        | Gap                                                                  | Criteria                                                      | Evidence                                                                                                                                                                        | Suggested fix                                                                                                  |
| ----- | -------- | ------------ | -------------------------------------------------------------------- | ------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------- |
| KI-06 | Low      | Product-wide | No user-controlled font size / dyslexia-oriented font preference yet | WCAG 1.4.4 (browser zoom Supports; in-app preference missing) | Appearance settings cover theme/branding only (`resources/js/pages/settings/appearance.tsx`). app-ui #358 / #359 add the shared pattern; do not duplicate here until they land. | Ship appearance preferences for text size / font when app-ui merges them; verify reflow at 400% / ~320 CSS px. |

## Closed in this remediation

| ID    | Was      | Fix                                                                                                       |
| ----- | -------- | --------------------------------------------------------------------------------------------------------- |
| KI-01 | Critical | Email-templates type switch is a `ToggleGroup` (no `role="tab"` / missing `aria-controls` panels).        |
| KI-02 | Serious  | Login and register no longer set positive `tabIndex`; skip link stays first in DOM order.                 |
| KI-03 | Serious  | `PageLayout` `scrollContent` uses `useScrollRegion` with `a11y.scrollableContent`.                        |
| KI-04 | Moderate | Light brand-colour hex input has the same `aria-label` as the dark field.                                 |
| KI-05 | Serious  | `useReturnFocus` on `ConfirmDestructiveDialog` and `TwoFactorSetupModal`; drawers already returned focus. |

## Already mitigated (not open gaps)

- During two-factor setup, **Enable 2FA** shows a spinner and exposes its busy state. **Cancel** is available while Signaculum reads the QR code and manual key. Focus returns to **Enable 2FA** after cancellation, after a read fails while **Cancel** has focus, or when Escape dismisses the setup dialog. Pest Browser covers keyboard dismissal in light and dark and verifies that a late response after cancellation cannot reopen the dialog.
- Skip link and single main landmark: `resources/js/components/skip-to-content.tsx`, `resources/js/layouts/app/app-sidebar-layout.tsx`, `resources/js/layouts/auth/auth-simple-layout.tsx`.
- Focus after Inertia navigation: `resources/js/hooks/use-focus-after-navigation.ts` / `focus-after-navigation.tsx` (wired in `resources/js/app.tsx`).
- Live announcements for toasts / shared status: `resources/js/lib/live-announcer.ts`, settings save bar (`settings-form-actions.tsx`).
- Table scroll regions: `useScrollRegion` on `TablePanel` and table wrappers.
- OAuth consent scopes list is labelled; approve/deny are named submit controls (`resources/js/pages/oauth/authorize.tsx`).
- End-session confirmation has a document title and primary Sign out control (`resources/js/pages/oauth/logout.tsx`).
- Front-channel logout iframes are `aria-hidden` with translated iframe titles (`resources/js/pages/oauth/frontchannel-logout.tsx`).

## Audit artefacts

- Pest Browser axe smoke (`tests/Browser/A11ySmokeBrowserTest.php`) covers login (including skip-link tab order), email templates, appearance hex names, dashboard scroll region, and organisation settings overlay focus — light and dark (login also high contrast) — with `assertNoAccessibilityIssues(1)` (no critical/serious).
- Original ACR pass used ad-hoc Playwright + axe-core on a Flock site against `DemoSeeder` data; email-templates was the only axe critical then (`aria-valid-attr-value` → KI-01).
- Front-channel logout interstitial was reviewed in source; live axe deferred because it requires a completed RP-initiated logout with registered `frontchannel_logout_uri` values.
