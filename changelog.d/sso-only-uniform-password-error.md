### Security

- **SSO-only mode no longer reveals that a password is right.** A correct password of a user who must use upstream SSO reached the two-factor challenge or got its own error. It now fails like a wrong one, with the same message, lockout count and time. This also covers LDAP accounts.
