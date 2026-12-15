# 0003. Send HSTS on production HTTPS

Date: 2026-12-15

## Context

Signaculum delegated HSTS to the reverse proxy. Self-hosted deployments could miss the header if the proxy did not supply it.

## Decision

Apply the F56 policy in Signaculum's global HTTP middleware so it covers browser and OIDC responses. On production HTTPS, send `Strict-Transport-Security: max-age=31536000` by default. Configure the duration through `security.hsts_max_age_seconds`.

## Alternatives considered

Relying solely on the proxy leaves the default dependent on each host. Adding `includeSubDomains` or `preload` extends the policy beyond the product hostname and can affect hosts that the operator does not control.

## Consequences

A proxy that already sends HSTS should use the same value. Set `SECURITY_HSTS_MAX_AGE_SECONDS=0` if the proxy should send the only header. Configure `TRUSTED_PROXIES` for self-hosted TLS termination so Laravel can recognise forwarded HTTPS requests.

[Implementation](https://github.com/qiick-io/signaculum-core/pull/431) · [Fleet decision and rule F56](https://github.com/qiick-io/app-ui/pull/462)
