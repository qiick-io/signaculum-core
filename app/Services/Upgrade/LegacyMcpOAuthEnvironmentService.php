<?php

declare(strict_types=1);

namespace App\Services\Upgrade;

use App\Services\SettingsRepositoryService;
use Illuminate\Support\Env;
use Qiick\Settings\Contracts\SettingsContract;
use RuntimeException;

/** Allows deployment to save retired MCP choices while ordinary boots refuse them. */
final readonly class LegacyMcpOAuthEnvironmentService
{
    private const array SWITCHES = [
        'MCP_OAUTH_ENABLED' => SettingsRepositoryService::MCP_OAUTH_ALLOWED,
        'MCP_OAUTH_CIMD_ENABLED' => SettingsRepositoryService::MCP_CIMD_ALLOWED,
    ];

    public function __construct(private SettingsContract $settings) {}

    public static function guardBoot(?string $command): void
    {
        if (in_array($command, ['package:discover', 'config:clear', 'signaculum:upgrade'], true)) {
            return;
        }

        $variables = array_filter(
            ['MCP_OAUTH_MIGRATIONS_CLIENT_ORGANISATION_TRIGGER', ...array_keys(self::SWITCHES)],
            Env::getRepository()->has(...),
        );

        if ($variables !== []) {
            throw new RuntimeException(
                'Retired MCP OAuth environment variables: '.implode(', ', $variables).'. '
                .'Run signaculum:upgrade --force to save the opt-outs, then remove the variables.',
            );
        }
    }

    public function preserveOptOuts(): void
    {
        $settings = [];

        foreach (self::SWITCHES as $variable => $setting) {
            if (Env::getRepository()->has($variable)
                && filter_var(Env::get($variable), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== true) {
                $settings[$setting] = false;
            }
        }

        if ($settings === []) {
            return;
        }

        $revision = $this->settings->revision(SettingsRepositoryService::GROUP_APP);
        $current = $this->settings->all(SettingsRepositoryService::GROUP_APP);
        $changes = array_filter(
            $settings,
            static fn (string $key): bool => ($current[$key] ?? null) !== false,
            ARRAY_FILTER_USE_KEY,
        );

        if ($changes !== []) {
            // The installed audit package records the setting changes inside the write transaction.
            $this->settings->set($changes, expectedRevision: $revision);
        }
    }
}
