# Install

How to bring up a new Signaculum instance. Updates use [Upgrade](./upgrade.md) — never run `composer create-project` again on an existing tree.

## Requirements

| Requirement      | Notes                                                                                                                                                                                                 |
| ---------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **PHP 8.4+**     | Pinned in `.php-version` / `composer.json` (`^8.4`).                                                                                                                                                  |
| **Composer 2**   | PHP dependencies.                                                                                                                                                                                     |
| **Node.js 26**   | Pinned in `.nvmrc` and `package.json` `engines`.                                                                                                                                                      |
| **Database**     | **SQLite** (default for install, tests and CI); **MySQL 8** or **PostgreSQL 17** for production if you prefer.                                                                                        |
| **HTTPS**        | Required in production for cookies, passkeys and OIDC redirects. Local: [Laravel Herd](https://herd.laravel.com) with `herd secure`.                                                                  |
| **Queue worker** | Needed for mail (verification, password reset, organisation invitations, email-code login), outbound [webhooks](./webhooks.md) and back-channel logout jobs.                                          |
| **Scheduler**    | Cron `php artisan schedule:run` every minute. Laravel 13 keeps that command alive for the rest of the minute so outbound retries can run every five seconds. `schedule:work` is the local equivalent. |

Queue, cache and session default to the `database` driver. The [activity log purge](./activity-log.md#cache-store) requires `CACHE_STORE=database` or `redis`. Redis is optional (Horizon when Redis is configured).

## Composer (recommended)

Packagist does not publish `qiick/signaculum-core` yet. Until it does, clone the repository or use Docker. When Packagist has the package:

```bash
composer create-project --no-dev qiick/signaculum-core my-signaculum
cd my-signaculum
nvm use   # Node 26
php artisan signaculum:install
```

Pin a release if needed: `qiick/signaculum-core:^1.0@beta` until a later channel exists. Pre-tag smoke from git: `composer create-project --no-dev qiick/signaculum-core:dev-develop my-signaculum` (needs `"minimum-stability": "dev"` / `@dev` as Composer requires).

`create-project` only copies `.env` (if missing) and runs `key:generate`. It does **not** migrate. First-run is `signaculum:install`:

- Writes `.env` (name, URL, database)
- Migrates
- Creates Passport keys (`storage/oauth-*.key`) when missing
- Creates the first id_token signing key (`signaculum:rotate-signing-key`)
- Syncs built-in roles and permissions
- Optionally runs `npm install` and `npm run build` (skip with `--no-npm`)

Non-interactive (CI / Docker): always SQLite today.

```bash
php artisan signaculum:install --no-interaction --force
```

Pass `--force` to overwrite an existing local `.env`. The installer refuses production and runtime-configured hosts, including with `--force`. Provision those hosts through your [deployment pipeline](./runbooks/deploy.md). The installer accepts `--no-owner` for scripts that explicitly defer owner setup.

Start a queue worker after install (Compose samples already run one; bare metal: `php artisan queue:work` or `composer run dev` locally).

## First run

Set `APP_URL` to your public Signaculum URL and configure a delivery mailer through the runtime environment so the first owner can receive their verification link. After migrating, preparing keys and syncing permissions, run this command on the server:

```bash
php artisan signaculum:setup-link
```

Open the printed `/setup#token=…` link within one hour. Enter the organisation name and the first owner's account details. Signaculum creates the organisation and its owner, grants the owner instance super-admin access, and signs them in. Open the verification link from the owner's inbox in the signed-in browser to access administration. Create scoped API keys later under Settings → Account → API keys.

Each link works once. Running the command again replaces the previous link. Setup closes permanently as soon as the instance has a user.

## Docker Compose quick start

Keep `APP_KEY`, `OIDC_TOKEN_ENCRYPTION_KEY` and `PASSKEYS_USER_HANDLE_SECRET` stable and independent. For a fresh checkout, this command generates all three in a private file.

```bash
test -f .env || (umask 077; printf 'APP_KEY=base64:%s\nOIDC_TOKEN_ENCRYPTION_KEY=%s\nPASSKEYS_USER_HANDLE_SECRET=%s\n' \
  "$(openssl rand -base64 32)" "$(openssl rand -hex 32)" "$(openssl rand -hex 32)" > .env)
docker compose up --build
# App: http://localhost:8080
# Health: GET /health/live · GET /health/ready
docker compose exec signaculum php artisan signaculum:rotate-signing-key
docker compose exec signaculum php artisan signaculum:setup-link
```

The sample uses `RUN_MIGRATIONS=true` to migrate and sync permissions on boot. Open the link in your browser and follow [First run](#first-run).

Multi-arch images publish to `ghcr.io/qiick-io/signaculum-core` on a `v*` tag only (after the maintainer releases). Until then, build from this Compose file.

## Contributors (git clone)

```bash
git clone https://github.com/qiick-io/signaculum-core.git
cd signaculum-core
nvm use
composer setup          # install, .env, key, migrate, passport:keys, npm, build
# or: composer install && cp .env.example .env && php artisan key:generate
#     && php artisan migrate && php artisan passport:keys
#     && php artisan signaculum:rotate-signing-key && npm ci && npm run build
```

Local site: Laravel Herd at `https://signaculum-core.test` (`herd link`, `herd secure`), then `composer run dev` (Vite + queue worker + Pail).

## Health probes

Unauthenticated:

- `GET /health/live` — process up, no I/O
- `GET /health/ready` — the database and authentication secret checks pass. On failure it returns `503` with the failing checks by name.

Run `php artisan signaculum:check` before serving traffic to validate `OIDC_TOKEN_ENCRYPTION_KEY` and `PASSKEYS_USER_HANDLE_SECRET`. The Docker entrypoint runs this check on startup.

## Next steps

1. Complete [First run](#first-run) to sign in as the instance owner.
2. Review Settings → Authentication & security: password policy, optional email-code login, optional breached-password check — [Password policy](./password-policy.md). Public self-registration stays off; add users through invitations.
3. Register an OIDC application — [OIDC clients](./clients.md).
4. Create organisations and invite members — [Organisations](./organisations.md). Optional: require MFA enrolment per organisation.
5. (Optional) Create Admin API keys under Settings → Account → API keys — [Admin REST API](./admin-api.md).
6. (Optional) Register outbound webhooks under Settings → Webhooks — [Webhooks](./webhooks.md). Keep a queue worker running.
7. Back up Passport and signing keys — [Key rotation and backup](./key-rotation-and-backup.md).
8. Wire a qiick app with [`qiick/laravel-oidc`](https://github.com/qiick-io/laravel-oidc) (`php artisan oidc:configure`).

Protocol details: [OIDC profile](./oidc-profile.md).
