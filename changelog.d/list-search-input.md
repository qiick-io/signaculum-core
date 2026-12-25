### Changed

- **People search.** The Users list and `GET /api/v1/users` match every word of the search in the first name, last name or email, so a full name finds its person.

### Fixed

- **List search.** `%` and `_` are ordinary characters in every list search, in the browser and in the Admin API. Before, `john_smith` also matched `john.smith`, and `_` returned every row.
- **Long searches.** A search longer than 255 characters uses its first 255. Before, it was ignored and showed the whole list. The activity log export refuses it.
- **Malformed links.** A list, sign-in code or authorization link that repeats a text parameter as an array, such as `?search[]=x`, no longer gives a server error.
