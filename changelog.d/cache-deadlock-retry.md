### Fixed

- **Rate-limited endpoints under load on MySQL.** With the default `database` cache store, parallel requests to endpoints such as `/oauth/introspect` and `/oauth/token` could answer `500` when a rate limit window expired. The store now sends a write again after a database deadlock. Limits still apply, and a store that keeps failing still refuses the request.
- **`GET /api`.** The bare `/api` address answers its 404 as JSON with an `error` code, like every other unknown API address, instead of an HTML page.
