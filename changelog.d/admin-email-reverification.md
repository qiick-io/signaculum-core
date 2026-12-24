### Security

- **Changed email addresses.** An email changed by an instance admin or an installation API key is no longer treated as verified, so the `email_verified` claim stays `false` until the user opens the verification link. Before, only changes by delegated admins asked for verification.
