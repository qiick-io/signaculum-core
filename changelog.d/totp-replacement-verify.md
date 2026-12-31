### Security

- **Authenticator replacement.** A confirmed authenticator app stays active until its replacement's code is verified; a forced enable no longer swaps the seed in place. A verified replacement signs out the account's other browsers, revokes its OIDC tokens as a password change does, logs `two_factor_replaced`, notifies the owner, and claims the verification code so it cannot also confirm a sensitive action. See [Two-factor setup](docs/two-factor-setup.md#replace-an-authenticator-app).
