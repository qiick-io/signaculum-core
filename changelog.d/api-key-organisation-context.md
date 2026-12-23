### Security

- **API keys.** The organisation of an Admin API request now comes from the route or from the key's stored binding, never from the `X-Organisation-Id` header. The binding applies on every route, also on those that name no organisation.

### Upgrade notes

- Tenant keys no longer need the `X-Organisation-Id` header. Clients that send the right one keep working, and a request that names another organisation is still refused.
