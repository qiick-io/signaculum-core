### Changed

- **Deactivated accounts.** The token endpoint now checks that the account is active before it issues tokens from an authorization code or a device code. Deactivation also revokes the codes the user approved earlier, so reactivating the account does not make them usable again.
- **Sign-out redirects.** A deleted application can no longer send the browser to its post-logout redirect URI.
