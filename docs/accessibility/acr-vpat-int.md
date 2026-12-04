# qiick Accessibility Conformance Report

International Edition (Based on VPAT® Version 2.5)

“Voluntary Product Accessibility Template” and “VPAT” are registered service marks of the Information Technology Industry Council (ITI).

| Field | Value |
| --- | --- |
| **Name of Product/Version** | Signaculum (qiick-io/signaculum-core) 1.0.0-beta.1 |
| **Report Date** | 4 December 2026 |
| **Product Description** | Self-hosted OpenID Connect identity provider (Laravel + Inertia/React): end-user sign-in (password, email code, passkeys, 2FA), OAuth/OIDC consent, device authorization, RP-initiated and front-channel logout, organisations and memberships, and instance administration (users, applications, groups, API keys, agents, activity log, appearance and instance settings). |
| **Contact Information** | Accessibility barriers: open a GitHub issue on [qiick-io/signaculum-core](https://github.com/qiick-io/signaculum-core) with the `documentation` or `bug` label, or use the private channel in `SECURITY.md` when personal data is involved. |
| **Notes** | Scope is the Signaculum **admin UI**, authenticated account settings, and OIDC/OAuth browser surfaces of this repository as shipped at version 1.0.0-beta.1 on branch `develop` (commit `2daf5f8a`). Operators’ own organisation branding colours that fail contrast, third-party relying-party UIs, and non-browser API/MCP clients are out of scope. AAA is not evaluated. Companion gap list: [known-issues.md](./known-issues.md). Related operator-facing material: [accessibility.md](../accessibility.md) (WCAG 2.2 AA verification notes). |
| **Evaluation Methods Used** | (1) Ad-hoc Playwright (Chrome channel) + axe-core WCAG 2.x A/AA tags on login, email-code login, forgot-password, register (403 when self-registration is off), dashboard, organisations (+ Acme detail), admin (users, applications, activity logs, groups, API keys, agents), settings (profile, appearance, security, sessions, connected applications, instance, localization, instance security, email templates, webhooks), OAuth consent (`/oauth/authorize`), device user-code (`/oauth/device`), and end-session confirmation (`/oauth/end-session`) — in light and dark — on an isolated Flock site with `DemoSeeder` data. (2) Keyboard probes (Tab order on login; landmarks / skip link / `html lang` / document title) and screen-reader-oriented code review (skip link, landmarks, live regions, labelled icon controls, `useScrollRegion` / `PageLayout scrollContent`, OIDC consent/logout markup, overlay focus return). Full VoiceOver/NVDA pass of every screen was not re-run for this ACR. There is no Pest Browser axe smoke suite in this repository yet. |

## Applicable Standards/Guidelines

| Standard/Guideline | Included In Report |
| --- | --- |
| Web Content Accessibility Guidelines 2.0 | Level A (Yes), Level AA (Yes), Level AAA (No) |
| Web Content Accessibility Guidelines 2.1 | Level A (Yes), Level AA (Yes), Level AAA (No) |
| Web Content Accessibility Guidelines 2.2 | Level A (Yes), Level AA (Yes), Level AAA (No) |
| Revised Section 508 standards published January 18, 2017 and corrected January 22, 2018 | Yes |
| EN 301 549 Accessibility requirements for ICT products and services – V3.1.1 (2019-11) AND V3.2.1 (2021-03) | Yes (chapters 9–12) |

## Terms

The terms used in the Conformance Level information are defined as follows:

- **Supports**: The functionality of the product has at least one method that meets the criterion without known defects or meets with equivalent facilitation.
- **Partially Supports**: Some functionality of the product does not meet the criterion.
- **Does Not Support**: The majority of product functionality does not meet the criterion.
- **Not Applicable**: The criterion is not relevant to the product.
- **Not Evaluated**: The product has not been evaluated against the criterion. This can only be used in WCAG Level AAA criteria.

---

## WCAG 2.x Report

Tables cover WCAG 2.0, 2.1, and 2.2 success criteria at Levels A and AA. Criteria marked “2.1 and 2.2” or “2.2 only” apply when that version is in scope.

### Table 1: Success Criteria, Level A

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| **1.1.1 Non-text Content** | Supports | Decorative icons use `aria-hidden` (e.g. OAuth consent scope checks). Brand logos expose meaningful `alt` / empty decorative handling through the appearance branding controls. |
| **1.2.1 Audio-only and Video-only (Prerecorded)** | Not Applicable | Product UI does not ship prerecorded audio-only or video-only media. |
| **1.2.2 Captions (Prerecorded)** | Not Applicable | No prerecorded synchronized media in the product UI. |
| **1.2.3 Audio Description or Media Alternative (Prerecorded)** | Not Applicable | No prerecorded synchronized media in the product UI. |
| **1.3.1 Info and Relationships** | Partially Supports | Shell forms, filter bars, and admin tables use labels, headers, and field wrappers. Appearance light hex colour text input is not programmatically tied to the field label (the `htmlFor` targets the native colour swatch only) ([KI-04](./known-issues.md)). Email-templates type selector is a `role="tab"` list without matching tab panels ([KI-01](./known-issues.md)). |
| **1.3.2 Meaningful Sequence** | Supports | Document order matches reading order in shell layouts; skip link targets `#main-content` (`skip-to-content.tsx`). |
| **1.3.3 Sensory Characteristics** | Supports | Instructions do not rely on shape, size, or location alone; status uses text and semantic tokens. |
| **1.4.1 Use of Color** | Supports | Status badges and alerts combine colour with text; nav active state uses non-colour cues. |
| **1.4.2 Audio Control** | Not Applicable | No auto-playing audio. |
| **2.1.1 Keyboard** | Partially Supports | Primary auth, admin, and OIDC consent/logout flows are keyboard operable. `PageLayout` with `scrollContent` creates an overflowing scroll region without making it focusable ([KI-03](./known-issues.md)). Some controlled overlays lack a reliable focus return path ([KI-05](./known-issues.md)). |
| **2.1.2 No Keyboard Trap** | Supports | Dialogs, sheets, menus, and drawers dismiss with Escape; drawer implements a return-focus helper. |
| **2.1.4 Character Key Shortcuts** (2.1 and 2.2) | Supports | No single-character shortcuts that activate without modifiers in product chrome on the audited screens. |
| **2.2.1 Timing Adjustable** | Supports | No short session timeouts that cannot be extended for essential reading/input beyond platform auth. Front-channel logout interstitial auto-continues after a short delay with a documented continue URL (code review of `frontchannel-logout.tsx`). |
| **2.2.2 Pause, Stop, Hide** | Supports | No essential moving content without control; reduce-motion / theme preferences are respected in CSS. |
| **2.3.1 Three Flashes or Below Threshold** | Supports | UI does not flash. |
| **2.4.1 Bypass Blocks** | Partially Supports | Skip to content is present (`skip-to-content.tsx`; layouts `app-sidebar-layout.tsx`, `auth-simple-layout.tsx`). Positive `tabIndex` values on the login (and register) form pull those controls ahead of the skip link in the tab order ([KI-02](./known-issues.md)). |
| **2.4.2 Page Titled** | Supports | Inertia pages set document titles via app head conventions (confirmed on login, dashboard, end-session). |
| **2.4.3 Focus Order** | Partially Supports | Focus moves to `#main-content` after Inertia navigation (`use-focus-after-navigation`); Radix overlays generally restore focus. Login/register positive `tabIndex` disorder ([KI-02](./known-issues.md)). Remaining controlled overlays without a trigger can leave focus on `body` on close ([KI-05](./known-issues.md)). |
| **2.4.4 Link Purpose (In Context)** | Supports | Icon-only controls use translated `aria-label` / `a11y.*` keys on audited screens. |
| **2.5.1 Pointer Gestures** (2.1 and 2.2) | Supports | No multipoint or path-based gestures required. |
| **2.5.2 Pointer Cancellation** (2.1 and 2.2) | Supports | Standard click/tap activation on controls. |
| **2.5.3 Label in Name** (2.1 and 2.2) | Supports | Visible text matches accessible names on audited controls; axe `button-name` / label rules clean on the sampled screens. |
| **2.5.4 Motion Actuation** (2.1 and 2.2) | Not Applicable | No device-motion actuation. |
| **3.1.1 Language of Page** | Supports | `<html lang>` follows UI locale (`en` / `it` / `de`) on Inertia pages (confirmed `en` on dashboard). |
| **3.2.1 On Focus** | Supports | Focus does not trigger unexpected context changes. |
| **3.2.2 On Input** | Supports | Changing inputs does not unexpectedly change context without user action. |
| **3.2.6 Consistent Help** (2.2 only) | Supports | Help and settings entry points stay in consistent chrome locations across authenticated layouts. |
| **3.3.1 Error Identification** | Supports | Validation surfaces `aria-invalid` / field errors on auth and settings forms. |
| **3.3.2 Labels or Instructions** | Partially Supports | Shell and most fields labelled. Appearance light hex naming gap: [KI-04](./known-issues.md). |
| **3.3.7 Redundant Entry** (2.2 only) | Supports | Auth flows do not re-ask data already provided in the same process beyond platform norms. |
| **4.1.1 Parsing** | Supports | WCAG 2.2 notes parsing obsolete for modern browsers; markup is well-formed React/HTML on Inertia pages. |
| **4.1.2 Name, Role, Value** | Partially Supports | Landmarks and native controls support name/role/value. Gaps: email-templates tabs without panels ([KI-01](./known-issues.md)); unfocusable `scrollContent` regions ([KI-03](./known-issues.md)); appearance hex names ([KI-04](./known-issues.md)). |

### Table 2: Success Criteria, Level AA

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| **1.2.4 Captions (Live)** | Not Applicable | No live synchronized media. |
| **1.2.5 Audio Description (Prerecorded)** | Not Applicable | No prerecorded synchronized media. |
| **1.3.4 Orientation** (2.1 and 2.2) | Supports | Layouts work in portrait and landscape. |
| **1.3.5 Identify Input Purpose** (2.1 and 2.2) | Supports | Auth and profile inputs use appropriate autocomplete where applicable. |
| **1.4.3 Contrast (Minimum)** | Supports | Theme tokens and axe `color-contrast` clean on all axe-scored screens in light and dark for this pass. Custom brand colours warn when below AA on Appearance. High-contrast mode available. |
| **1.4.4 Resize Text** | Partially Supports | Browser zoom supported; no in-app text-size / dyslexia font preference yet ([KI-06](./known-issues.md)). |
| **1.4.5 Images of Text** | Supports | UI text is real text, not images of text. |
| **1.4.10 Reflow** (2.1 and 2.2) | Supports | Shell layouts reflow; primary tasks usable at narrow widths. |
| **1.4.11 Non-text Contrast** (2.1 and 2.2) | Supports | Focus rings and control boundaries use theme tokens on audited surfaces. |
| **1.4.12 Text Spacing** (2.1 and 2.2) | Supports | Layouts do not clip when text spacing is increased within WCAG test metrics. |
| **1.4.13 Content on Hover or Focus** (2.1 and 2.2) | Supports | Tooltips/popovers are dismissible and hoverable per Radix patterns. |
| **2.4.5 Multiple Ways** | Supports | Sidebar navigation and direct URLs provide more than one way to reach primary destinations. |
| **2.4.6 Headings and Labels** | Partially Supports | Page headings and field labels generally present; light hex naming gap [KI-04](./known-issues.md). |
| **2.4.7 Focus Visible** | Supports | Focus rings via theme `ring` tokens; icon buttons keep visible focus. |
| **2.4.11 Focus Not Obscured (Minimum)** (2.2 only) | Supports | Sticky chrome and drawers are designed not to fully obscure focused controls; residual overlay cases under [KI-05](./known-issues.md). |
| **2.5.7 Dragging Movements** (2.2 only) | Supports | No dragging required for essential tasks on the audited Signaculum surfaces. |
| **2.5.8 Target Size (Minimum)** (2.2 only) | Supports | Control scale defaults to 32px; compact `sm` used only for dense inline actions. |
| **3.1.2 Language of Parts** | Supports | UI strings come from locale files; no mixed-language chrome beyond user content. |
| **3.2.3 Consistent Navigation** | Supports | Sidebar/settings nav consistent across pages. |
| **3.2.4 Consistent Identification** | Supports | Components reuse consistent names and icons. |
| **3.3.3 Error Suggestion** | Supports | Validation messages identify the problem and correction when known. |
| **3.3.4 Error Prevention (Legal, Financial, Data)** | Supports | Destructive actions use confirmation dialogs; settings Save bars confirm writes. |
| **3.3.8 Accessible Authentication (Minimum)** (2.2 only) | Supports | Password paste allowed; password managers supported; passkeys, email-code login and 2FA available without cognitive function tests. |
| **4.1.3 Status Messages** (2.1 and 2.2) | Supports | Live regions for toasts and shared announcer (`live-announcer.ts`); settings save bar. |

### Table 3: Success Criteria, Level AAA

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| All WCAG 2.x Level AAA criteria | Not Evaluated | AAA is out of scope for this report. |

---

## Revised Section 508 Report

### Chapter 3: Functional Performance Criteria (FPC)

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| 302.1 Without Vision | Partially Supports | Screen-reader-oriented structure exists (landmarks, skip link, live regions). Email-templates tab wiring, scroll-region, login tab order, and overlay focus gaps limit equivalence ([known-issues.md](./known-issues.md)). |
| 302.2 With Limited Vision | Partially Supports | Contrast modes and zoom; no in-app large-text preference ([KI-06](./known-issues.md)). |
| 302.3 Without Perception of Color | Supports | Status not colour-only. |
| 302.4 Without Hearing | Supports | No hearing-required content in admin or OIDC UI. |
| 302.5 With Limited Hearing | Supports | No audio-dependent UI. |
| 302.6 Without Speech | Supports | Speech not required. |
| 302.7 With Limited Manipulation | Partially Supports | Keyboard supported for primary tasks; scrollable `PageLayout` region, login tab order, and some overlay focus returns remain ([KI-02](./known-issues.md), [KI-03](./known-issues.md), [KI-05](./known-issues.md)). |
| 302.8 With Limited Reach and Strength | Supports | Standard pointer/keyboard targets. |
| 302.9 With Limited Language, Cognitive, and Learning Abilities | Partially Supports | Clear labels and errors generally; OIDC consent and admin screens remain demanding. |

### Chapter 4: Hardware

Not Applicable — Signaculum is software (web application); no hardware ICT is supplied.

### Chapter 5: Software

Signaculum is a web application accessed through browsers. Criteria that apply only to platform software (502 Interoperability with Assistive Technology for non-web, 503 Applications) are **Not Applicable**; web content is reported via WCAG tables above and Chapter 5 WCAG mapping below.

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| 501.1 Scope – Incorporation of WCAG 2.0 AA | Partially Supports | See WCAG 2.x tables (product targets WCAG 2.2 AA; residual gaps listed in [known-issues.md](./known-issues.md)). |
| 502 Interoperability with Assistive Technology | Not Applicable | Web content, not platform software. |
| 503 Applications | Not Applicable | Web content, not platform software. |
| 504 Authoring Tools | Not Applicable | Signaculum is an identity provider, not an authoring tool for end-user published web content in the Section 508 sense of this chapter. |

### Chapter 6: Support Documentation and Services

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| 602.2 Accessibility and Compatibility Features | Partially Supports | Accessibility behaviour is documented in-repo (`docs/accessibility.md`, this ACR). |
| 602.3 Electronic Support Documentation | Partially Supports | Docs are HTML/Markdown. Conformance of any external docs site is not fully re-audited in this report. |
| 602.4 Alternate Formats for Non-Electronic Support Documentation | Not Applicable | Support is electronic. |
| 603.2 Information on Accessibility and Compatibility Features | Partially Supports | This ACR and accessibility docs; no separate phone support script. |
| 603.3 Accommodation of Communication Needs | Supports | GitHub issues and security contact accept text; no voice-only channel required. |

---

## EN 301 549 Report

### Chapter 9: Web (cross-reference)

Chapter 9 maps to WCAG 2.1 Level AA (EN 301 549 V3.2.1). Signaculum is evaluated to **WCAG 2.2 A/AA** (superset for web). Conformance for Clause 9 equals the WCAG tables above: **Partially Supports** overall where WCAG rows are Partially Supports; **Supports** / **Not Applicable** otherwise. Do not duplicate every WCAG row here.

| Clause | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| 9.1–9.4 WCAG 2.1 Level A and AA success criteria | Partially Supports | See WCAG Tables 1–2. Open gaps [KI-01](./known-issues.md)–[KI-06](./known-issues.md). |

### Chapter 10: Non-web documents

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| 10.x Non-web documents | Not Applicable | Product does not ship non-web electronic documents as the primary ICT. Exported files created by operators are outside this ACR. |

### Chapter 11: Software

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| 11.1–11.5 Non-web software | Not Applicable | Signaculum is delivered as web content (Clause 9), not closed non-web software. |

### Chapter 12: Documentation and support services

| Criteria | Conformance Level | Remarks and Explanations |
| --- | --- | --- |
| 12.1.1 Accessibility and compatibility features | Partially Supports | Documented in `docs/accessibility.md`, this ACR, and product notes. |
| 12.1.2 Accessible documentation | Partially Supports | Markdown/HTML documentation; full docs-site audit deferred. |
| 12.2.2 Information on accessibility and compatibility features | Partially Supports | Same as 12.1.1 / Section 508 603.2. |
| 12.2.3 Effective communication | Supports | Text-based GitHub / security channels. |
| 12.2.4 Accessible documentation (support) | Partially Supports | Same as 12.1.2. |

---

## Legal disclaimer

This Accessibility Conformance Report is based on evaluation of Signaculum 1.0.0-beta.1 on `develop` at `2daf5f8a` as of 4 December 2026. It is provided for procurement and operator information. Automated testing and code review cannot guarantee the absence of all barriers. Conformance claims apply only to the product version and scope described above. VPAT® is a registered service mark of ITI; this document follows the VPAT® 2.5 International edition structure in Markdown form.
