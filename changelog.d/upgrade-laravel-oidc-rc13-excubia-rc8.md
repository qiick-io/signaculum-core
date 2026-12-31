### Changed

- Bumps `qiick/laravel-oidc` to 1.0.0-rc.13 and `qiick/excubia-core` to 1.0.0-rc.8. No database migration.

### Upgrade notes

- Before deploying, flush caches and queues that may still hold a serialized `ProviderConfigurationData` from an earlier `laravel-oidc` release, and drain workers so no job deserializes an old payload. See [UPGRADING.md](UPGRADING.md) and the [laravel-oidc rc.13 notes](https://github.com/qiick-io/laravel-oidc/blob/v1.0.0-rc.13/UPGRADING.md#100-rc13-from-100-rc12).
- Exception payloads from Excubia now mask `file:` URLs and standalone absolute paths more broadly; review saved Excubia searches if you ingest exceptions. See the [excubia-core rc.8 notes](https://github.com/qiick-io/excubia-core/blob/v1.0.0-rc.8/UPGRADING.md#100-rc7-to-100-rc8).