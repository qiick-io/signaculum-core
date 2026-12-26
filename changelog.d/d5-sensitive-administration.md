### Security

- **Administrative actions.** Require identity confirmation to deactivate a user, start impersonation, turn off required instance two-factor authentication, or grant roles through groups, memberships and invitations.
- **Group roles.** Group managers can grant a role only when they hold every permission it confers, including roles inherited by joining a group.
- **Organisation ownership.** Grant the owner role in the web console with identity confirmation. The Admin API continues to grant ordinary organisation roles.
- **Installation API keys.** Permanently revoke keys issued by a deactivated user, including keys issued by users who are already inactive at upgrade.
