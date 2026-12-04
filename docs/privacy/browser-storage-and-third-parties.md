# Browser storage and third parties

What this product stores in the browser (cookies, `localStorage`, `sessionStorage`, IndexedDB) and every third-party origin the browser contacts, for the ePrivacy Directive and GDPR. "Strictly necessary" means the item is needed to serve the page or run a feature the person asked for; "user-requested preference" means it remembers a choice the person made and is not strictly necessary, so it needs consent where the ePrivacy Directive applies.

A PR that adds a cookie, a browser-storage key or an outbound browser request updates this page.

## Cookies

| Name                          | Purpose                                                                           | Lifetime                         | Category                  |
| ----------------------------- | --------------------------------------------------------------------------------- | -------------------------------- | ------------------------- |
| `signaculum-session`          | Session identification (name from `SESSION_COOKIE`, default `<app-slug>-session`) | `SESSION_LIFETIME` (120 minutes) | Strictly necessary        |
| `XSRF-TOKEN`                  | CSRF token, read by JavaScript and sent as `X-XSRF-TOKEN`                         | Session                          | Strictly necessary        |
| `appearance`                  | Theme choice (light/dark/system), applied before paint for SSR hydration          | 365 days                         | User-requested preference |
| `accessibility_high_contrast` | High-contrast mode, applied before paint for SSR hydration                        | 365 days                         | User-requested preference |
| `accessibility_reduce_motion` | Reduce-motion mode, applied before paint for SSR hydration                        | 365 days                         | User-requested preference |
| `sidebar_state`               | Sidebar expanded or collapsed (set by the shadcn `Sidebar`)                       | 7 days                           | User-requested preference |

`signaculum-session` is `HttpOnly`; `XSRF-TOKEN` and the preference cookies must be readable by JavaScript. All are `Secure` when served over HTTPS and `SameSite=Lax`. The preference cookies are not `__Host-` prefixed.

## Browser storage

### localStorage

| Key                           | Purpose                          | Category                  |
| ----------------------------- | -------------------------------- | ------------------------- |
| `appearance`                  | Theme choice (light/dark/system) | User-requested preference |
| `accessibility_high_contrast` | High-contrast toggle             | User-requested preference |
| `accessibility_reduce_motion` | Reduce-motion toggle             | User-requested preference |

### sessionStorage and IndexedDB

None.

## Third-party origins the browser contacts

| Origin                                                    | Type                                | Purpose and what is sent                                                                                                                                                                                                                                                                                                                                                                                                            | Self-hostable?                                                                                                                                                     |
| --------------------------------------------------------- | ----------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Each relying party's registered `frontchannel_logout_uri` | Hidden logout iframes (`frame-src`) | OIDC Front-Channel Logout 1.0: when a person signs out, the browser loads a hidden iframe per relying party the person has an open session with, so the relying party ends its own session. The request carries the visitor's IP address and, when the client requires session identification, the `iss` (issuer) and `sid` (OIDC session id) query parameters. The origins are external and configured per client by the operator. | No — relying-party origins are controlled by each client. The `frame-src` policy is restricted to the configured origins and only on the logout interstitial page. |

This is the only third-party origin the browser contacts, and only during logout. Fonts and realtime are served from the operator's own infrastructure (see below).

## Self-hosted, no external dependency

- **Fonts:** `@fontsource-variable/geist` and `@fontsource-variable/geist-mono` are bundled in the build and served from the same origin.
- **Realtime:** Laravel Reverb is self-hosted; the `pusher-js` client is bundled, so the WebSocket connects to the operator's own server.
- **Vite dev server:** present only in local development, never in a production build.
- **npm dependencies:** bundled by Vite; the browser loads no runtime CDN script, style or font.
