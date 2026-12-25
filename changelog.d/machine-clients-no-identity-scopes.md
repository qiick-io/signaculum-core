### Security

- **Client credentials.** An application or agent can no longer get an access token with the scopes `openid`, `profile` or `email`, which identify a signed-in person. The token endpoint answers `invalid_scope`.

### Upgrade notes

- A machine client that requests `openid`, `profile` or `email` with `grant_type=client_credentials` must stop sending them. They never gave it any data.
