### Fixed

- **Organisation two-factor and offboarding.** When a queue worker is killed while it ends a member's sessions in connected apps, the job runs again, up to three attempts. Before, it was lost after the first one: those sessions stayed open and the apps got no back-channel logout.
