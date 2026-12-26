# Roles and permissions

Signaculum follows app-ui `docs/roles-and-permissions.md` and uses Laravel Access for organisation scoping.

## Package

- `spatie/laravel-permission` enables teams in `config/permission.php` with `organisation_id` as the team column. Signaculum assigns built-in instance roles inside the reserved platform team (C29).
- [`qiick/laravel-access`](https://github.com/qiick-io/laravel-access) (`^0.1@beta`, `config/access.php`) owns the effective-permission resolver, the one `Gate::before`, the `permission:` route middleware, the two-factor middleware, the FormRequest helper, the group tables and the `principals` table. Signaculum binds its role names, its two-factor rule and its refusals (`App\Services\Access\*Service`).
- API actors (Admin API keys, Passport bearer tokens: `ACCESS_API_GUARDS=api,api-key`) never get the super-admin pass; model policies decide for them.
- Direct `hasPermission()` calls outside Policies are listed in `qiick-standards.json` `access.direct_checks` and checked by `DirectPermissionChecksTest`.
- Organisation membership roles are stored in `organisation_user.roles`. They provision live Laravel Access grants and feed the OIDC `orgs` claim.

## Built-in roles

| Role          | Behaviour                                                                                           |
| ------------- | --------------------------------------------------------------------------------------------------- |
| `super-admin` | Instance access and the web permission bypass, subject to resource policy invariants.               |
| `admin`       | Every `PermissionEnum` permission, with administration scoped to organisations the user can manage. |
| `reader`      | Every `can-show-*` permission, subject to the same resource boundaries.                             |

OAuth applications, instance settings, global user creation and installation key issuance require a `super-admin`. Admin user lists, the group member picker and the activity log require management access to the relevant organisations.

## Commands

- `php artisan signaculum:sync-permissions` — creates missing permissions, ensures built-in roles and their defaults, writes `resources/js/enums/permission-enum.ts`. Run from `signaculum:install` and `signaculum:upgrade`.
- `php artisan signaculum:setup-link` — open the first-owner wizard on an empty instance.
- `php artisan signaculum:create-user` — add a user to an initialized instance (asks email, password and role).
- `php artisan signaculum:make-admin {email}` — grant/revoke the `super-admin` role on an existing user.

If all prior accounts were erased, run `php artisan signaculum:create-user --role=super-admin` interactively to recover instance access. Erased account records keep the first-owner wizard closed.

## Initial super-admin

`config/super_admin.php` reads `INITIAL_SUPER_ADMIN_*`. `CreateSuperAdminSeeder` runs only in `local` / `testing` with a non-empty password. The password must meet the password policy (see [password-policy.md](password-policy.md)); `.env.example` sets a local development passphrase.

## User groups

Manage groups under **Admin → Groups**. Organisation groups have names unique within their organisation and accept only its members. Instance groups are managed by super-admins, and only instance groups can confer the super-admin role (C30). Laravel Access resolves direct roles and current group assignments, including membership expiration.

A group manager can grant a role only when they hold every permission it confers. The same limit applies when they add a member to a group that carries the role or manage an existing group. See [Identity confirmation](identity-confirmation.md) for role grants that require a fresh confirmation.

## Principals

`principals` is qiick/laravel-access' table with `access.principals.organisation_required = true` and `instance_types = ['instance_service']` (read when the migration runs: never change them afterwards). Signaculum adds the restrict foreign key to `organisations`. Principals are created and deactivated through `PrincipalDirectory`; deactivating one revokes its Admin API keys (`RevokeDeactivatedPrincipalApiKeysListener`). Types are `user`, `service` and `agent`: agent and service principals (#317, Admin → Agents, `can-show-agents` / `can-manage-agents`) own a `client_credentials`-only client, and deactivating one, or its owner, also revokes that client and its tokens (`RevokeDeactivatedPrincipalClientsListener`). Reactivating a user reactivates only the membership principals deactivated as `admin` by the user deactivation.

## Former `is_instance_admin`

Before beta every `is_instance_admin = true` user was migrated to `super-admin`, then the column was dropped. UI capability checks use `useCan()` / shared `auth.permissions`; the users list still exposes `is_instance_admin` as a derived “holds super-admin” flag for the grant/revoke toggle.
