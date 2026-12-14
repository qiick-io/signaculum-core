<?php

declare(strict_types=1);

use App\Actions\CheckpointLegacyAuditChainAction;
use App\Enums\ActivityEventEnum;
use App\Services\SettingsRepositoryService;
use App\Services\Upgrade\LegacyMcpOAuthEnvironmentService;
use Illuminate\Support\Facades\DB;
use Qiick\Audit\Models\Activity;
use Qiick\Settings\Contracts\SettingsContract;

/** A synthetic instance chain head sealed with the develop lockfile. */
function insertLegacyAuditHead(array $overrides = []): void
{
    DB::table('activity_log')->insert(array_replace([
        'public_id' => '01a2767e-47ff-7d74-b76a-8fd7d0a3a395',
        'log_name' => 'access',
        'event' => 'create',
        'description' => 'Resource access changed',
        'schema_version' => 2,
        'chain_position' => 1,
        'content_hash' => 'sha256:v1:2b758bb3076e72d8d52fb4907c7f2537a46bf5e47d5f235af713747606cfd317',
        'personal_digest' => 'sha256:v1:e8c736f5952e38f1267eace667a3984aa824e23479a758762c0f638969768406',
        'personal_salt' => '960314e46c83c0efec4e391b65e32ba6',
        'created_at' => '2020-01-01 00:00:00',
        'updated_at' => '2020-01-01 00:00:00',
    ], $overrides));
}

test('upgrading preserves the beta audit head and seals retained and new rows with the RC key', function () {
    insertLegacyAuditHead();
    $action = app(CheckpointLegacyAuditChainAction::class);

    expect($action->execute())->toBeTrue()
        ->and($action->execute())->toBeFalse()
        ->and(config('audit.chain.keyed'))->toBeTrue();

    activity('audit')->event('post_cutover')->log('New audit event');
    $this->travel(10)->minutes();
    $this->artisan('audit:seal')->assertSuccessful();
    $this->artisan('audit:verify')->assertSuccessful();

    $checkpoint = Activity::query()->where('event', ActivityEventEnum::LegacyAuditChainCheckpoint->value)->sole();
    $legacy = Activity::query()->where('public_id', '01a2767e-47ff-7d74-b76a-8fd7d0a3a395')->sole();

    expect($checkpoint->properties?->get('heads')[0]['head']['content_hash'])
        ->toBe('sha256:v1:2b758bb3076e72d8d52fb4907c7f2537a46bf5e47d5f235af713747606cfd317')
        ->and($legacy->description)->toBe('Resource access changed')
        ->and($legacy->content_hash)->toStartWith('hmac-sha256:v1:')
        ->and($checkpoint->content_hash)->toStartWith('hmac-sha256:v1:')
        ->and(Activity::query()->where('event', 'post_cutover')->sole()->content_hash)->toStartWith('hmac-sha256:v1:');
});

test('upgrading refuses unverifiable or previously erased beta audit history', function (array $overrides) {
    insertLegacyAuditHead($overrides);

    expect(fn () => app(CheckpointLegacyAuditChainAction::class)->execute())->toThrow(DomainException::class)
        ->and(Activity::query()->where('event', ActivityEventEnum::LegacyAuditChainCheckpoint->value)->exists())->toBeFalse()
        ->and(Activity::query()->where('public_id', '01a2767e-47ff-7d74-b76a-8fd7d0a3a395')->sole()->content_hash)->toStartWith('sha256:v1:');
})->with([
    'changed sealed row' => [['description' => 'Changed evidence']],
    'historical erasure' => [['anonymised_at' => '2026-12-14 21:20:00', 'personal_salt' => null]],
]);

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
