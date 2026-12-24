### Fixed

- **Invitation and sign-in code emails.** The email is sent again when a queue worker is killed in mid-job or the mail server is briefly down, up to three attempts. Before, it was lost after the first one.
