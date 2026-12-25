### Security

- **Client credentials.** An application or agent can no longer get an access token with the scopes `openid`, `profile`, `email` or `qiick.orgs`, which are about a signed-in person. The token endpoint answers `invalid_scope`.

### Upgrade notes

- A machine client that requests `openid`, `profile`, `email` or `qiick.orgs` with `grant_type=client_credentials` must stop sending `scope`. Those scopes never gave it any data.
