### Changed

- **Deactivated accounts.** The token endpoint now checks that the account is active before it issues tokens from an authorization code or a device code, refreshes tokens or signs an ID token. Deactivation also revokes the codes the user approved earlier, and a browser session that deactivation ended can no longer approve a consent, so reactivating the account does not make old approvals usable.
- **Sign-out redirects.** A deleted application can no longer send the browser to its post-logout redirect URI.
