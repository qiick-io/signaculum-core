### Security

- **SSO-only mode no longer reveals that a password is right.** A correct password of a user who must use upstream SSO reached the two-factor challenge or got its own error. It now fails like a wrong one, with the same message, lockout count and time. This also covers LDAP accounts. See [GHSA-hwx7-v8mf-mw76](https://github.com/qiick-io/laravel-oidc/security/advisories/GHSA-hwx7-v8mf-mw76).
- **An identity provider outage no longer ties up the server.** Back-channel logout requests asked an unreachable provider again each time, so many of them could occupy every worker. `qiick/laravel-oidc` 1.0.0-rc.7 now pauses between attempts. See [GHSA-pfhw-348h-hx4w](https://github.com/qiick-io/laravel-oidc/security/advisories/GHSA-pfhw-348h-hx4w).
