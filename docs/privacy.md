# Privacy

The personal data Signaculum stores, why, for how long, who else receives it, and how a person's data is exported and erased (fleet conventions F29 and F37). The operator is the controller; this page is what they copy into their own records. A PR that adds a column or an outbound call with personal data updates this page.

For the cookies, browser-storage keys and third-party origins the browser contacts, see [browser-storage-and-third-parties.md](privacy/browser-storage-and-third-parties.md).

## Personal data

| Table.column                                                                            | What                                                                                              | Why                                                      | Kept until                                                                                                                                 |
| --------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------- | -------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------ |
| `users.first_name`, `last_name`, `email`, `username`, `locale`, `timezone`              | name, email address, username, preferences                                                        | sign-in, the OIDC `profile` / `email` claims             | the account is erased                                                                                                                      |
| `users.subject`                                                                         | public UUID (OIDC `sub`)                                                                          | the identity relying parties key on                      | kept on the erased tombstone (a pseudonym, no longer linked to a person)                                                                   |
| `users.password`, `two_factor_*`, `remember_token`, `passkeys`                          | credential hashes, authenticator secrets, passkeys                                                | sign-in and second factor                                | the account is erased                                                                                                                      |
| `users.last_login_at`, `last_login_ip`, `failed_login_attempts`, `locked_until`         | last sign-in, IP address, lockout state                                                           | security, brute-force lockout                            | the account is erased                                                                                                                      |
| `users.ldap_guid`, `ldap_dn`                                                            | directory link                                                                                    | read-only LDAP / AD sync                                 | the account is erased, or the directory entry is unlinked                                                                                  |
| `sessions` (`ip_address`, `user_agent`)                                                 | IP address, browser                                                                               | browser sessions                                         | `SESSION_LIFETIME`, or the account is erased                                                                                               |
| `oidc_sessions`, `client_sessions`                                                      | which relying parties the person signed in to                                                     | single logout (back- and front-channel)                  | logout, or the account is erased                                                                                                           |
| `user_identities`                                                                       | upstream issuer and subject, link and observed sign-in metadata                                   | upstream sign-in                                         | unlinking or account erasure, which leaves an anonymised tombstone                                                                         |
| `oidc_logout_revocations`                                                               | upstream issuer, subject and session identifiers, token replay fingerprint and receipt timestamps | upstream session revocation and logout replay prevention | expiry or account erasure, which clears attributable identifiers and retains replay protection until expiry                                |
| `oauth_access_tokens`, `oauth_refresh_tokens`, `oauth_auth_codes`, `oauth_device_codes` | grants to relying parties                                                                         | OAuth 2.0 / OIDC                                         | revoked or expired, plus 7 days (`passport:purge`, daily; a token family goes once none of its tokens is usable), or the account is erased |
| `email_login_codes.email`, `password_reset_tokens.email`                                | email address with a one-time code                                                                | email-code login, password reset                         | expiry (`model:prune`, daily), or the account is erased                                                                                    |
| `organisation_user`, `organisation_invitations.email`                                   | memberships and roles, invited email addresses                                                    | organisations and the `orgs` claim                       | removal, the invitation's acceptance or revocation, or the account is erased                                                               |
| `principals`, `user_group_user`, `model_has_roles`                                      | the person's principals, groups and roles                                                         | access control (`qiick/laravel-access`)                  | the account is erased (principals stay as anonymised tombstones)                                                                           |
| `api_keys` (`owner_id`, `created_by`, `last_used_ip`, `last_used_user_agent`)           | key owner and last use                                                                            | Admin API audit                                          | revocation; anonymised when the owner is erased                                                                                            |
| `activity_log.properties` (`ip`, `user_agent`, `identifier`, changed attributes)        | IP address, browser, typed sign-in name, profile changes                                          | security audit                                           | Settings → General sets retention with a 365-day minimum. Security logs have a 730-day minimum. Eligible rows are anonymised on erasure.   |
| `webhook_deliveries.payload`, `subject_public_id`                                       | event bodies (subject, email, name)                                                               | outbound webhooks                                        | bodies 30 days, delivery rows 90 days (`outbound:prune-deliveries`, daily); bodies cleared when the person is erased                       |
| `notifications`                                                                         | notices to the person                                                                             | in-app and mail notices                                  | the account is erased                                                                                                                      |
| `erasure_requests.subject`                                                              | encrypted snapshot of the person's ids and identifiers                                            | resumable erasure                                        | the erasure completes (the snapshot is then dropped)                                                                                       |

## Processors and outbound destinations

| Destination                            | Receives                                                                                                             | Configured by                           |
| -------------------------------------- | -------------------------------------------------------------------------------------------------------------------- | --------------------------------------- |
| Mail provider (`MAIL_MAILER`)          | recipient address, mail content (verification, reset, email codes, invitations, admin notices)                       | the operator                            |
| Relying parties (OIDC / OAuth clients) | the claims of the scopes the person consents to (`sub`, `email`, `name`, `orgs`, …) and logout tokens (`sub`, `sid`) | the operator registers each application |
| Webhook endpoints                      | `user.*` and `organization.membership_changed` events (subject, and for some events email and name)                  | the operator, under Settings → Webhooks |
| LDAP / AD directory                    | nothing is sent; the directory is read (bind with the operator's account)                                            | the operator, when LDAP is enabled      |

Sign-in codes and invitation links are queued by row ID. Signaculum keeps the delivery value encrypted in its database and clears it after delivery or use. Daily cleanup clears expired delivery values. The digest verifies the credential.

## Records of processing

The product's part of the operator's record of processing (GDPR Art. 30). The operator adds their name, contact, data protection officer and the transfers their own hosting makes.

| Processing activity              | Purpose                                               | Legal basis (Art. 6)    | People          | Data categories                                 | Recipients                       | Transfers outside the EEA  | Retention                                     |
| -------------------------------- | ----------------------------------------------------- | ----------------------- | --------------- | ----------------------------------------------- | -------------------------------- | -------------------------- | --------------------------------------------- |
| User accounts and single sign-on | sign-in, access control, identity for relying parties | (b) contract            | users           | name, email, username, credentials, preferences | relying parties, mail provider   | as the operator configures | until the account is erased                   |
| Organisations                    | membership and roles in organisations                 | (b) contract            | users, invitees | memberships, roles, invited email               | relying parties (`orgs` claim)   | as the operator configures | until removed or erased                       |
| Security log                     | detecting and investigating abuse                     | (f) legitimate interest | users, visitors | IP address, browser, typed sign-in name         | none                             | none                       | 730 days or the longer period set in Settings |
| Outbound webhooks                | keeping the operator's systems in sync                | (f) legitimate interest | users           | subject, email, name in event bodies            | the operator's webhook endpoints | as the operator configures | 30 days (bodies), 90 days (rows)              |

The daily cleanup applies the longer of the period set in Settings and the applicable minimum. The security minimum applies to authentication, security, access and API key logs. A legal hold can extend either period.

## Privacy by default

What Signaculum does out of the box (Art. 25):

- Outbound webhooks and LDAP sync are off until the operator configures them.
- Only the fields needed to sign in are required; the username and profile fields are optional.
- Relying parties receive only the claims of the scopes the person consents to.
- Nothing leaves the server unless the operator configures a destination (see Telemetry).

## Export and erasure

- **Export:** Settings → Profile → export (`GET /settings/profile/export`, throttled) returns one JSON document with the person's account, organisations, sessions, grants and upstream OIDC records attributable to that account. Secrets (password and token hashes, keys) are left out.
- **Erasure:** Settings → Profile → delete account. The resumable erasure (`ErasureOrchestratorService`, conformance C17) writes an `erasure_requests` case, locks the person out, then runs the API keys, outbound, product, settings, access and audit erasers; `signaculum:resume-erasures` (hourly) finishes a case a failure interrupted. What is kept afterwards and why:
    - the user row, as a soft-deleted tombstone with every personal column replaced: API keys and audit rows reference it, and the audit trail must stay intact;
    - activity log rows, with the person's values replaced by `[erased]`: security audit;
    - their API keys, revoked and anonymised: audit links.
- **Telling recipients (Art. 19):** subscribed webhook endpoints receive `user.deleted` (the subject only) when the erasure completes. The completion entry in the activity log (`erasure_completed`) lists `webhook_recipient_endpoint_ids`, the endpoints that were sent data about the person and are still known (delivery rows are pruned after 90 days), so the operator can tell them. Relying parties hold their own copies of the claims; the operator tells them.

## Telemetry

None. Nothing is sent off the server unless the operator turns a feature on and configures its destination; each such feature is listed under processors above.
