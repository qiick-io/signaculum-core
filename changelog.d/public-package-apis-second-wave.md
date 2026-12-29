### Changed

- Excubia heartbeats and optional runtime and exception pushes run every 15 minutes by default. Excubia sends reports and telemetry to versioned endpoints. See the [upgrade notes](UPGRADING.md#28-december-release-candidates) for scheduler and firewall settings.
- API keys marked as exposed stop authenticating immediately, including during a rotation grace period.
