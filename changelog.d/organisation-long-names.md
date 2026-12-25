### Changed

- **Names.** A first name and a last name can each have up to 127 characters (it was 255), in the profile, the user form, first-owner setup, `signaculum:create-user` and the Admin API. Stored names are not changed; a longer one has to be shortened at the next edit.

### Fixed

- **Organisations.** A person whose full name is longer than 255 characters can create and join organisations. On MySQL and PostgreSQL this was a server error.
- **Renamed people.** The name of an agent's owner follows a change of the person's name.
