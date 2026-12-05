# Settings adoption in Signaculum

Signaculum follows the [one fleet settings map](https://github.com/qiick-io/app-ui/issues/394). API keys live only under **Account → API keys**. Installation and organisation keys share that console; admins filter by perimeter. Jobs, System, Sidebar, Performance, Roles and Permissions are documented as absent until those screens ship. Signaculum has no AI features, so the AI group is omitted.

| Divergence / absence | reason | decision | review_by |
| --- | --- | --- | --- |
| Sidebar, Performance | Instance has no sidebar module order or performance console yet. | [app-ui #394](https://github.com/qiick-io/app-ui/issues/394) | 2027-05-01 |
| Roles, Permissions | Access settings pages are not built; Spatie roles stay managed through users and groups. | [app-ui #394](https://github.com/qiick-io/app-ui/issues/394) | 2027-05-01 |
| Jobs, System | No Horizon/jobs or install health settings page yet (`/health/*` stays outside Settings). | [app-ui #394](https://github.com/qiick-io/app-ui/issues/394) | 2027-05-01 |
| Key form | The organisation field selects the credential perimeter (empty = installation). Resource scopes keep write-implies-read. | [Signaculum #367](https://github.com/qiick-io/signaculum-core/issues/367) | 2027-05-01 |
| Date range picker | The range picker keeps its two-bound calendar and date-only selection. When a filter needs time, its editable bounds use the localized shared DatePicker and commit with Apply. | [Signaculum #365](https://github.com/qiick-io/signaculum-core/issues/365) | 2027-05-01 |
| Rotation expiry | The row action sends the key’s current expiry to the existing bounded rotation endpoint. Rotating a secret from the list keeps its expiry. | [Signaculum #365](https://github.com/qiick-io/signaculum-core/issues/365) | 2027-05-01 |

**Instance → Integrations** holds outbound webhooks (Plug icon). **Account → Connected apps** holds apps with access to the signed-in account (AppWindow). Email templates stay in the **Mail** product domain group. Instance theme and branding stay under **Instance → Appearance**; the personal colour mode stays on **Account → Profile**. Every key requires an expiry (form default 90 days, maximum 365 days, enforced on the server).
