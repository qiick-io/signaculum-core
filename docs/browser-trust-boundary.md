# Browser trust boundary

Organisation memberships and instance grants scope directory and palette queries.
Changes to a user account also require authority over every organisation the user
belongs to and compare the actor's membership rank with the target's in each.

Possession of a browser session allows ordinary account operations. Sensitive
exports and administration require identity confirmation within five minutes.
Email changes and destructive ownership or account operations use a proof bound
to the action and draft. Changes to client routes, webhook destinations,
super-admin group assignments and authentication factors also require
confirmation. A passkey holder confirms with a passkey or password plus TOTP.
A saved recovery code or a fresh recovery-code sign-in can authorize one lost-factor
recovery. Removing a lost factor opens a short enrollment window for its replacement.
Passkey-only users can save recovery codes in Security after confirming with their passkey.
They can use a code to enrol a replacement before removing a lost passkey.
Recovery assurance cannot approve account, organisation, or administration changes.
Directory accounts confirm their password by binding to LDAP. An impersonated
session cannot use confirmation.
The [shared confirmation dialog](https://github.com/qiick-io/app-ui/tree/aa56c0ddf05a8eab55851bc537caba719ea10dd4/registry/src/components)
uses the app-ui registry revision pinned by Signaculum.

The browser runs only scripts bearing the response nonce or loaded by an
authorized script. Production connection destinations are same-origin. A
front-channel logout response may frame the relying parties registered for that
logout. Transactional mail inserts template values as text.
