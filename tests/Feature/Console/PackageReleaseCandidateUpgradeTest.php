<?php

declare(strict_types=1);

use App\Services\SettingsRepositoryService;
use App\Services\Upgrade\LegacyMcpOAuthEnvironmentService;
use Illuminate\Support\Facades\DB;
use Qiick\Audit\Models\Activity;
use Qiick\Settings\Contracts\SettingsContract;

test('the audit check that the upgrade runs refuses seals of a beta', function () {
    config(['cache.default' => 'database']);
    $this->artisan('audit:check')->assertSuccessful();

    DB::table('activity_log')->insert([
        'public_id' => '01a2767e-47ff-7d74-b76a-8fd7d0a3a395', 'log_name' => 'access', 'description' => 'Resource access changed', 'chain_position' => 1,
        'content_hash' => 'sha256:v1:2b758bb3076e72d8d52fb4907c7f2537a46bf5e47d5f235af713747606cfd317', 'created_at' => '2026-12-01 00:00:00',
    ]);

    $this->artisan('audit:check')->assertFailed();
});

test('retired MCP switches refuse ordinary boots and carry off or invalid values over once', function () {
    $_ENV['MCP_OAUTH_ENABLED'] = 'false';
    $_ENV['MCP_OAUTH_CIMD_ENABLED'] = 'invalid';

    try {
        expect(fn () => LegacyMcpOAuthEnvironmentService::guardBoot('about'))->toThrow(RuntimeException::class, 'MCP_OAUTH_ENABLED');

        LegacyMcpOAuthEnvironmentService::guardBoot('package:discover');
        LegacyMcpOAuthEnvironmentService::guardBoot('signaculum:upgrade');
        app(LegacyMcpOAuthEnvironmentService::class)->preserveOptOuts();
        app(LegacyMcpOAuthEnvironmentService::class)->preserveOptOuts();
    } finally {
        unset($_ENV['MCP_OAUTH_ENABLED'], $_ENV['MCP_OAUTH_CIMD_ENABLED']);
    }

    $settings = app(SettingsContract::class);

    expect($settings->bool(SettingsRepositoryService::MCP_OAUTH_ALLOWED))->toBeFalse()
        ->and($settings->bool(SettingsRepositoryService::MCP_CIMD_ALLOWED))->toBeFalse()
        ->and(Activity::query()->where('log_name', 'settings')->where('event', 'created')->count())->toBe(2);
});
