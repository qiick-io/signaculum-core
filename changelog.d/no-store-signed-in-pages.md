### Security

- **Back after a logout.** The Back button no longer shows the previous page with its data after a person logs out. Pages of a signed-in person are sent with `Cache-Control: no-store`, and the browser history of the app is encrypted with a key that the first signed-out page clears.
