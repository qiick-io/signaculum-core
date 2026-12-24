### Fixed

- **Creating the same thing twice at once.** Two simultaneous requests with the same organisation slug, email, username or group name now give the second one a validation error. It got a server error. Two simultaneous password reset requests for one account get the same answer.
- **Applications.** A list of redirect URIs too long for the database gives a validation error.
- **Names.** Unicode controls that show a name reversed are removed from submitted names.
- **Users.** The user form accepts an email with capital letters and stores it in lower case.
- **Notifications.** Opening `/notifications` in the browser leads to the dashboard. It showed raw JSON.
