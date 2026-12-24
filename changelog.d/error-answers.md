### Fixed

- **Error pages.** An unexpected error shows Signaculum's own error page, and an expired page goes back to where you were with a message. Both showed the framework's page.
- **OAuth token endpoint.** A request with malformed JSON gets an `invalid_request` error in JSON. It got an HTML page.
- **Admin API.** The message of a 404 no longer names an internal class, and `POST /users` returns the stored time zone.
- **Browser tab.** The title uses the instance name from Settings → General.
