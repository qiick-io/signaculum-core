### Fixed

- **Activity log.** Actions of a signed-in person in the browser are now recorded with the actor kind `web_session`. They were recorded as `unattended`, the kind of scheduled jobs and commands. Existing entries stay as they are.
