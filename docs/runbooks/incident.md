# Incident response

## First steps

1. Identify the affected instance and preserve its UTC application, proxy, queue and audit logs. Save a restricted snapshot before making destructive changes.
2. For suspected credential compromise, isolate the instance and stop the affected workers through the deployment supervisor. Use `php artisan down` when the service must refuse traffic during containment.
3. Notify the maintainer using the private channel in [SECURITY.md](../../SECURITY.md). Keep incident details in the private incident record.
4. Revoke or rotate exposed secrets according to the [secrets inventory](./secrets.md). A compromised OIDC signing key must be removed from verification, including logout hints, once the successor is ready. Coordinate cache purges with relying parties. Keep traffic paused while the compromised key can still issue tokens.
5. Restore from a known-good backup if needed. Confirm readiness, signing and token issuance before bringing workers and the service back.

## After the incident

Record the incident date, affected records and clients, cause, containment, time to recover and follow-up change in the private incident record.
