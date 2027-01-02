### Fixed

- **Large installations.** Admin agents and connected apps load in pages. The agent creation form searches manageable organisations without loading the entire directory.
- **Account data and offboarding.** Account downloads stream personal records in batches. LDAP sync pages directory entries and checks for missing users only after a successful scan. Organisation and account removal process members, principals and credentials in batches.

### Upgrade notes

- **LDAP sync.** The directory must support the [Simple Paged Results control](docs/ldap.md#sync-behaviour). A rejected control or failed page stops the sync before it checks for missing users and preserves the last successful sync time.
