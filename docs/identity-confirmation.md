# Identity confirmation

Signaculum opens the shared confirmation dialog when an administrator submits a sensitive action. The confirmation is fresh for five minutes and a proof for a write applies once to the submitted action. An account with a passkey or confirmed authenticator uses a user-verified passkey or password plus an authenticator code. A password-only account confirms with its password. Cancelling leaves the action unapplied.

The console requires confirmation for these actions:

- Deactivating a user and starting an impersonation. Reactivation uses the normal account-management permission.
- Switching off required two-factor authentication under **Settings → Authentication & security**.
- Adding a role to a group, adding a member to a group with roles, or restoring a group that carries roles.
- Adding an organisation member, updating their roles, or sending or resending an invitation with roles.

The usual action permissions still apply. A group manager can grant a role only if they hold every permission it confers, including when a member inherits that role from a group. An organisation owner grant still requires ownership authority.

Opening **Settings → Authentication & security** and making other changes there still requires recent password confirmation.

The Admin API authorizes user deactivation with the `users:write` scope and its current access checks. Browser and API deactivation both permanently revoke installation API keys issued by that user.
