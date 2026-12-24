### Changed

- **Activity log export.** `causer_id` and `subject_id` are now public UUIDs, and a new `changes` column has the old and new values. An invalid date, action or log is refused; it gave an empty or an unfiltered file.

### Fixed

- **Activity log.** A sign-in or a failed sign-in no longer adds a second "updated" entry that names the account. An admin unlock has its own entry. Access changes have readable names, and model changes say which kind of record changed.
