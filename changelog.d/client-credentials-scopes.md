### Security

- **Client credentials.** An application or agent can no longer get an access token with the wildcard scope `*`. The token endpoint answers `invalid_scope`. A resource server that trusts the scope could read `*` as every permission. Tokens issued before the upgrade keep the scope until they expire.
