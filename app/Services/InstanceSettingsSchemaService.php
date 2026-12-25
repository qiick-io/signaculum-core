<?php

declare(strict_types=1);

namespace App\Services;

use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Definition;

/** Declares the product's typed settings and classifies its secrets. */
final readonly class InstanceSettingsSchemaService implements SettingsSchemaContract
{
    public function __construct(private SettingsRepositoryService $settings) {}

    public function definitions(): array
    {
        $definitions = [];

        foreach ($this->settings->defaults() as $key => $default) {
            $definition = match (true) {
                is_bool($default) => Definition::bool($key),
                is_int($default), $key === SettingsRepositoryService::ACTIVITY_MAX_ROWS => Definition::int($key),
                is_array($default) => Definition::json($key),
                default => Definition::string($key),
            };

            $definitions[] = $definition->default($default);
        }

        return [
            ...$definitions,
            Definition::bool(SettingsRepositoryService::MCP_OAUTH_ALLOWED)->default(true),
            Definition::bool(SettingsRepositoryService::MCP_CIMD_ALLOWED)->default(true),
            Definition::string(LdapSettingsService::BIND_PASSWORD_KEY)->secret(),
            Definition::string(LdapSettingsService::LAST_SYNCED_KEY)->in(LdapSettingsService::SYNC_GROUP),
            Definition::string(SetupTokenService::SETTING_KEY)->in(SetupTokenService::SETTINGS_GROUP)->secret(),
            ...array_map(
                static fn (string $key): Definition => Definition::bool($key)->in(UpstreamOidcSettingsService::GROUP)->default(false),
                [
                    UpstreamOidcSettingsService::ENABLED,
                    UpstreamOidcSettingsService::PROVISION_USERS,
                    UpstreamOidcSettingsService::AUTO_LINK,
                    UpstreamOidcSettingsService::SSO_ONLY,
                    UpstreamOidcSettingsService::FRONT_CHANNEL_LOGOUT,
                ],
            ),
        ];
    }
}
