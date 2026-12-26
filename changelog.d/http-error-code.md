### Changed

- **Admin API errors.** A 4xx response without a more specific code now has `"error": "http_error"`, the code that every qiick product uses. It was `bad_request`.

### Upgrade notes

- If an Admin API client checks `error` for `bad_request`, change it to `http_error`. The HTTP status and the other codes stay the same. OAuth and OpenID Connect errors do not change.
