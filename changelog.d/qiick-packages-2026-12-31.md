### Security

- **API keys of a deactivated or recovered person.** Deactivating a person revokes the API keys they own for good (`admin`, or `system` for LDAP sync and account deletion). Replacing a lost second factor with a recovery code revokes them with `security`, together with the person's OIDC grants and other browser sessions. An admin reset of two-factor authentication revokes them with `two_factor_reset`. Organisation, service and agent keys stay valid.
- **Admin API keys of a deactivated admin.** Deactivating a person also revokes, in the same transaction, the instance Admin API keys they created (`admin` or `system`). Reactivation does not restore them. The other instance admins get a mail naming each key that still worked.
- Updated Access to 1.0.0-rc.15, OIDC to 1.0.0-rc.14, API Keys to 1.0.0-rc.12, Outbound to 1.0.0-rc.9, Audit to 1.0.0-rc.17, HTTP Basics to 1.0.0-rc.10, Settings to 1.0.0-rc.9, MCP OAuth to 1.0.0-rc.12 and Excubia Core to 1.0.0-rc.9.
- Updated spomky-labs/cbor-php to 3.5.2 to address PKSA-mrw2-86qh-r9n4 (GHSA-g5f9-xc77-6mhq): deeply nested CBOR maps made passkey decoding slow and memory-hungry.

### Changed

- **Upgrade and audit initialisations.** `signaculum:upgrade` accepts the `audit:verify` exit `2` of Audit 1.0.0-rc.17, completes and prints one `Audit::acknowledgeChainInitialisation()` call per initialisation that awaits review.
- **Activity log labels** for `chain-evidence-initialised`, `chain-initialisation-acknowledged`, `historical-break-acknowledged` and `instance-super-admin-bootstrap`, in every locale.

### Upgrade notes

- Run `php artisan signaculum:upgrade --force`, then review and acknowledge each audit chain initialisation it lists. See [UPGRADING](UPGRADING.md#31-december-release-candidates).
