# Signaculum repository workflow

Read before opening or updating a PR, changing workflows or repository settings, or preparing a release.

One issue → one branch → one PR into `develop`. Never commit directly to `develop` or `main`.

1. `git checkout develop && git pull --ff-only`
2. `git checkout -b <type>/<issue>-<kebab-slug>` — types: feat, fix, refactor, chore, docs, test, perf, ci, build, security (example: `feat/42-discovery-document`).
3. Conventional Commits in English (`feat(oidc): add discovery document`).
4. Run the quality gates, then `git push -u origin HEAD`.
5. `gh pr create --base develop --title "<conventional title>"`.
6. Wait for green required checks and the maintainer’s explicit approval. The maintainer or Team Leader squash-merges the PR. Agents never merge PRs.

The `gh` token has the `workflow` scope (since 2026-11-05): workflow changes go through normal PRs, still in their **own commit**. The maintainer sets the required checks.

## Identity and security

- Use the maintainer’s Git identity and the `LucaGiardi20` GitHub account. Check `gh api user -q .login` returns `LucaGiardi20` before any `gh` write.
- Never use `--admin`, `--no-verify`, force-push to shared branches, or bypass branch protection.
- The repo is **public** (MIT); the maintainer made it public. Never change its visibility.
- Never commit `.env`, secrets, keys, tokens, personal phone numbers or email addresses. Only `.env.example`.

## Ask the maintainer first

- Releases: version bumps, tags, GitHub Releases, Docker/GHCR publishing, Packagist, `develop` → `main` merges.
- Any Composer or npm dependency the design does not name.
- Any change to the wire contract shared with `qiick/laravel-oidc`.
- Anything ambiguous, outside the design's scope, or needing secrets, accounts, paid services or repo settings.
