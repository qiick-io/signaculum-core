# Password policy

Signaculum uses the shared fleet password policy and password hash of `qiick/laravel-access` (NIST SP 800-63B-4). Instance admins see it under **Settings → Authentication & security**. The same rule applies to first-owner setup, password reset, password change, admin-created and admin-edited users (UI and Admin API), `signaculum:create-user` and the development seeder.

## Rule

| Setting                   | Default  | Notes                                                                 |
| ------------------------- | -------- | --------------------------------------------------------------------- |
| Password policy           | `strong` | At least 15 characters, at most 128. No composition rules, no expiry. |
| Reject breached passwords | **off**  | Opt-in Have I Been Pwned check (setting `breach_check`), see below    |

Every new password is also checked against a local blocklist of common passwords (no network) and may not be a password hash. Each new-password field shows the policy's guidance.

Only `strong` is accepted. NIST allows the shorter `medium` (12) and `weak` (8) policies only when every password sign-in also challenges a second factor. Signaculum does not guarantee that yet: an instance or organisation MFA requirement lets a user enrol a factor after the password, so the password can be the only factor.

## Reject breached passwords (Have I Been Pwned)

This check is **off by default**. Signaculum has no telemetry: the instance does not contact external services unless an admin turns this on.

When enabled, the package sends only the first five characters of the SHA-1 hash of the candidate password to the [Have I Been Pwned Pwned Passwords range API](https://haveibeenpwned.com/API/v3#PwnedPasswords) (k-anonymity, with padding). The full password and the full hash never leave the server. HIBP returns a list of matching suffixes; Signaculum compares locally.

If the instance cannot reach that API within three seconds, the password is accepted and only the HTTP status is logged. The local blocklist still applies.

## Hashing

Passwords are hashed with Argon2id (64 MiB memory, 4 iterations, 1 thread). Legacy bcrypt hashes still verify for passwords shorter than 72 bytes without a NUL byte, and are replaced with Argon2id at the user's next successful sign-in. The replacement only overwrites the hash that sign-in just verified, so a password reset or change committed at the same moment wins and that sign-in fails. A user whose old password is 72 bytes or longer resets it through **Forgot password**.

`php artisan access:check` fails when PHP lacks Argon2id, another hasher is in effect or the costs are too low. Run it on every host.
