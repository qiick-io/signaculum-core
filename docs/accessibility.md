# WCAG 2.2 AA verification

Signaculum targets [WCAG 2.2 AA](https://www.w3.org/TR/WCAG22/). This repository does not yet ship a Pest Browser axe smoke suite; conformance evidence for procurement is the formal ACR below. Shared `ui-quality` / WCAG 2.2 browser packs from app-ui should be wired when the product adopts them.

Formal procurement report: [Accessibility Conformance Report (VPAT® 2.5 INT)](./accessibility/acr-vpat-int.md) and [known issues](./accessibility/known-issues.md) (audit of 4 December 2026 on `develop` at `2daf5f8a`).

| Criterion                                 | Evidence and follow-up                                                                                                                                                                                                                    |
| ----------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 2.5.8 Target Size (Minimum)               | Shared control scale (default 32px). Review dense `sm` icon rows and untested overlays in context; bring in the shared `ui-quality` target-size script when wiring the full WCAG 2.2 browser pack from app-ui.                            |
| 2.4.11 Focus Not Obscured (Minimum)       | Sticky save bars and drawers follow the shell pattern. Focus-after-navigation is wired (`use-focus-after-navigation`); re-check Appearance and mobile widths after overlay focus-return fixes ([KI-05](./accessibility/known-issues.md)). |
| 2.5.7 Dragging Movements                  | No dragging required for essential Signaculum tasks on the audited surfaces.                                                                                                                                                              |
| 3.3.8 Accessible Authentication (Minimum) | Password fields allow paste; passkeys, email-code login and 2FA are available. Review password managers and hosted relying parties in their environment.                                                                                  |
| 3.3.7 Redundant Entry                     | Auth and settings flows avoid re-asking data already established in the same process beyond platform norms.                                                                                                                               |
| 3.2.6 Consistent Help                     | Settings and account entry points stay in consistent chrome locations across authenticated layouts.                                                                                                                                       |

When adopting the shared WCAG 2.2 scripts from app-ui (as in other qiick products), point `QIICK_WCAG22_*` at the app-ui checkout used by the [`ui-quality` workflow](../.github/workflows/ci.yml) and follow the [manual review template](https://github.com/qiick-io/app-ui/blob/develop/docs/accessibility.md#manual-review-template).
