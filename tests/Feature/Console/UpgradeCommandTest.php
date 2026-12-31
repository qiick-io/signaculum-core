<?php

declare(strict_types=1);

use App\Console\Commands\UpgradeCommand;
use App\Models\User;
use App\Services\Upgrade\UpgradeCacheWorkflow;
use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Qiick\Audit\Audit;
use Qiick\Outbound\Models\WebhookEndpointSecret;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyProcessTimedOutException;
use Symfony\Component\Process\Process as SymfonyProcess;

beforeEach(function (): void {
    // audit:check requires a cache store with shared locks, as in production.
    config(['cache.default' => 'database']);
});

test('signaculum:upgrade is registered', function () {
    expect(Artisan::all())->toHaveKey('signaculum:upgrade');
});

test('upgrade handle clears configuration before migrate, the lock and queue restart', function () {
    $source = file_get_contents(app_path('Console/Commands/UpgradeCommand.php'));
    expect($source)->toBeString();

    preg_match('/public function handle\(\): int\n    \{.*?\n    \}/s', $source, $matches);
    $handleBody = $matches[0] ?? '';

    expect(UpgradeCacheWorkflow::validateHandleWiring($handleBody))->toBe([]);

    $beginPosition = strpos($handleBody, 'beginUpgradeWithFreshConfiguration');
    $lockPosition = strpos($handleBody, 'waitForUpgradeLock');
    $syncPosition = strpos($handleBody, 'syncFromUpstream');

    expect($beginPosition)->not->toBeFalse()
        ->and($lockPosition)->not->toBeFalse()
        ->and($syncPosition)->not->toBeFalse()
        ->and($beginPosition)->toBeLessThan($lockPosition)
        ->and($lockPosition)->toBeLessThan($syncPosition);
});

test('upgrade waits for a lock and then exits cleanly when another upgrade holds it', function () {
    fakeUpgradeProcesses();
    $heldLock = Cache::lock(UpgradeCommand::LOCK_NAME, UpgradeCommand::LOCK_SECONDS);
    expect($heldLock->get())->toBeTrue();

    try {
        $this->artisan(UpgradeCommand::class, [
            '--force' => true,
            '--no-migrate' => true,
        ])
            ->expectsOutputToContain('Another signaculum:upgrade is already running.')
            ->assertFailed();
    } finally {
        $heldLock->release();
    }
});

test('a contending --sync-upstream upgrade does not merge while another upgrade holds the lock', function () {
    fakeUpgradeProcesses([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result("origin\nupstream\n"),
        'fetch --tags upstream' => Process::result(''),
        'rev-parse --verify refs/tags/v1.0.0' => Process::result("abc123\n"),
        'diff --name-status HEAD v1.0.0' => Process::result("M\tREADME.md\n"),
        'merge --no-edit v1.0.0' => Process::result(''),
    ]);
    $heldLock = Cache::lock(UpgradeCommand::LOCK_NAME, UpgradeCommand::LOCK_SECONDS);
    expect($heldLock->get())->toBeTrue();

    try {
        $this->artisan(UpgradeCommand::class, [
            '--sync-upstream' => 'v1.0.0',
            '--yes' => true,
            '--force' => true,
            '--no-migrate' => true,
        ])
            ->expectsOutputToContain('Another signaculum:upgrade is already running.')
            ->assertFailed();
    } finally {
        $heldLock->release();
    }

    Process::assertRanTimes(fn (PendingProcess $process): bool => implode(' ', upgradeGitArguments($process)) === 'merge --no-edit v1.0.0', 0);
});

test('upgrade refuses production without --force', function () {
    $this->app['env'] = 'production';

    $this->artisan(UpgradeCommand::class)
        ->expectsOutputToContain('Refusing to run in production without --force.')
        ->assertFailed();
});

test('upgrade refuses an API key quota store that is not shared in production', function (?string $defaultStore, ?string $quotaStore) {
    $this->app['env'] = 'production';
    fakeUpgradeProcesses();
    config([
        'cache.default' => $defaultStore,
        'api-keys.cache_store' => $quotaStore,
        'cache.stores.fallback' => ['driver' => 'failover', 'stores' => ['database', 'array']],
        'cache.stores.null-fallback' => ['driver' => 'failover', 'stores' => ['database', 'null']],
        'cache.stores.missing-fallback' => ['driver' => 'failover', 'stores' => ['database', 'missing']],
        'cache.stores.nested' => ['driver' => 'failover', 'stores' => ['database', 'middle']],
        'cache.stores.middle' => ['driver' => 'failover', 'stores' => ['redis', 'fallback']],
        'cache.stores.cycle' => ['driver' => 'failover', 'stores' => ['database', 'cycle']],
        'cache.stores.named' => ['driver' => 'null'],
    ]);

    $this->artisan(UpgradeCommand::class, ['--force' => true])
        ->expectsOutputToContain('API key quotas use a cache store that is not defined or not shared')
        ->doesntExpectOutputToContain('Running migrations…')
        ->assertFailed();
})->with([
    'the override wins over a shared default' => ['database', 'array'],
    'the default applies without an override' => ['array', null],
    'a failover store that falls back to array' => ['database', 'fallback'],
    'a failover store that falls back to null' => ['database', 'null-fallback'],
    'an array store inside nested failover stores' => ['database', 'nested'],
    'a failover store that contains itself' => ['database', 'cycle'],
    'an override without a definition' => ['database', 'missing'],
    'a default without a definition' => ['missing', null],
    'a failover member without a definition' => ['database', 'missing-fallback'],
    'the built-in null store as override' => ['database', 'null'],
    'the built-in null store as default' => ['null', null],
    'no default store, which Laravel reads as null' => [null, null],
    'a store with the null driver under another name' => ['database', 'named'],
]);

test('upgrade accepts a shared API key quota store in production', function (?string $quotaStore) {
    $this->app['env'] = 'production';
    fakeUpgradeProcesses();
    config([
        'cache.default' => 'database',
        'api-keys.cache_store' => $quotaStore,
        'cache.stores.outer' => ['driver' => 'failover', 'stores' => ['database', 'inner']],
        'cache.stores.inner' => ['driver' => 'failover', 'stores' => ['database', 'redis']],
    ]);

    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true])
        ->expectsOutputToContain('Upgrade complete.')
        ->assertSuccessful();
})->with(['the default' => null, 'nested failover stores that are all shared' => 'outer']);

test('upgrade clears a stale config cache, checks packages and restarts queues', function () {
    fakeUpgradeProcesses();

    $this->artisan(UpgradeCommand::class, [
        '--force' => true,
        '--no-migrate' => true,
    ])
        ->expectsOutputToContain('Checking API keys…')
        ->expectsOutputToContain('API keys configuration is ready.')
        ->expectsOutputToContain('Restarting queue workers…')
        ->expectsOutputToContain('Upgrade complete.')
        ->assertSuccessful();

    Process::assertRanTimes(fn (PendingProcess $process): bool => upgradeIsChildCommand($process, 'config:clear'), 1);
    Process::assertRanTimes(fn (PendingProcess $process): bool => upgradeIsChildCommand($process, 'config:cache'), 0);
});

test('upgrade migrates sealed activity from before the evidence table without losing or changing an entry', function () {
    fakeUpgradeProcesses();
    sealedActivityBeforeEvidence(hasOldPurge: false);
    $before = DB::table('activity_log')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    expect($before)->toHaveCount(4)->and($before[0])->not->toHaveKey('retention_digest');

    $this->artisan(UpgradeCommand::class, ['--force' => true])
        ->doesntExpectOutputToContain('They await review')
        ->expectsOutputToContain('Each initialisation awaits review')
        ->expectsOutputToContain("Qiick\\Audit\\Audit::acknowledgeChainInitialisation(null, 1, '', \$reviewer);")
        ->expectsOutputToContain('Upgrade complete.')
        ->assertSuccessful();

    $after = DB::table('activity_log')->whereIn('id', array_column($before, 'id'))->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();

    // Every column the entry had keeps its value; the upgrade only adds a signed retention digest.
    expect(array_map(fn (array $row): array => array_diff_key($row, ['retention_digest' => true]), $after))->toBe($before)
        ->and(array_filter(array_column($after, 'retention_digest'), fn (mixed $digest): bool => is_string($digest) && $digest !== ''))->toHaveCount(4)
        ->and(DB::table('audit_chain_evidence')->where('activity_table', 'activity_log')->where('chain_partition', '')->exists())->toBeTrue()
        ->and(Artisan::call('audit:verify', ['--json' => true]))->toBe(UpgradeCommand::AUDIT_PENDING_INITIALISATION)
        ->and(json_decode(Artisan::output(), true)['initialisations']['instance'][0])->toMatchArray(['sequence' => 1, 'is_acknowledged' => false]);

    Audit::acknowledgeChainInitialisation(null, 1, 'Compared with the backup taken before the upgrade.', User::factory()->create());

    expect(Artisan::call('audit:verify', ['--json' => true]))->toBe(Command::SUCCESS)
        ->and(json_decode(Artisan::output(), true))->toMatchArray(['breaks' => [], 'reviews' => [], 'historical_gaps' => 0, 'warnings' => []]);
});

test('upgrade completes with a review step for a purge gap from before laravel-audit 1.0.0-rc.14', function () {
    fakeUpgradeProcesses();
    sealedActivityBeforeEvidence(hasOldPurge: true);

    $this->artisan(UpgradeCommand::class, ['--force' => true])
        ->expectsOutputToContain('They await review')
        ->expectsOutputToContain('chain instance: seal positions 1-2')
        ->expectsOutputToContain("Qiick\\Audit\\Audit::acknowledgeHistoricalGaps(null, [1], '', \$reviewer);")
        ->expectsOutputToContain('Upgrade complete.')
        ->assertSuccessful();

    expect(Artisan::call('audit:verify', ['--json' => true]))->toBe(Command::FAILURE)
        ->and(json_decode(Artisan::output(), true)['reviews']['instance'][0])->toMatchArray(['first_position' => 1, 'last_position' => 2]);

    $reviewer = User::factory()->create();
    // The printed call keeps an empty reason, which the package refuses until the reviewer writes one.
    expect(fn () => Audit::acknowledgeHistoricalGaps(null, [1], '', $reviewer))->toThrow(InvalidArgumentException::class);

    Audit::acknowledgeHistoricalGaps(null, [1], 'Compared with the backup taken before the upgrade.', $reviewer);
    Audit::acknowledgeChainInitialisation(null, 1, 'Compared with the backup taken before the upgrade.', $reviewer);

    expect(Artisan::call('audit:verify', ['--json' => true]))->toBe(Command::SUCCESS)
        ->and(json_decode(Artisan::output(), true))->toMatchArray(['breaks' => [], 'reviews' => [], 'historical_gaps' => 1]);
});

test('upgrade still stops on a broken audit chain', function () {
    fakeUpgradeProcesses();
    sealedActivityBeforeEvidence(hasOldPurge: true);
    Artisan::call('migrate', ['--force' => true]);
    DB::table('activity_log')->where('description', 'purge-history-4')->update(['description' => 'tampered']);

    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true])
        ->expectsOutputToContain('Audit chain instance:')
        ->doesntExpectOutputToContain('Upgrade complete.')
        ->assertFailed();
});

test('upgrade converts an rc.5 webhook secret only on the first opted-in cutover', function () {
    fakeUpgradeProcesses();
    $endpoint = existingWebhook();
    $secret = WebhookEndpointSecret::query()->where('endpoint_id', $endpoint->id)->sole();
    $plaintext = $secret->secret;
    $legacySecret = storeLegacyOutboundSecret($secret);

    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true])
        ->expectsOutputToContain('holds rows in a legacy encryption format')
        ->assertFailed();

    $this->artisan('signaculum:upgrade-outbound', ['--convert-legacy' => true, '--dry-run' => true])
        ->expectsOutputToContain('Would re-encrypt 1 rows of webhook_endpoint_secrets.secret.')
        ->assertSuccessful();

    expect(DB::table('outbound_encryption_cutovers')->exists())->toBeFalse()
        ->and($secret->refresh()->getRawOriginal('secret'))->toBe($legacySecret);

    $options = ['--force' => true, '--no-migrate' => true, '--convert-legacy-outbound' => true];
    $this->artisan(UpgradeCommand::class, $options)
        ->expectsOutputToContain('Re-encrypted 1 rows of webhook_endpoint_secrets.secret.')
        ->expectsOutputToContain('Checking outbound webhooks…')
        ->assertSuccessful();

    $secret->refresh();
    expect(config('outbound.encryption.should_accept_legacy'))->toBeFalse()
        ->and($secret->getRawOriginal('secret'))->toStartWith('v2:')
        ->and($secret->secret)->toBe($plaintext)
        ->and(DB::table('outbound_encryption_cutovers')->count())->toBe(1);

    DB::table($secret->getTable())->where('id', $secret->id)->update(['secret' => $legacySecret]);

    $this->artisan(UpgradeCommand::class, $options)
        ->expectsOutputToContain('holds rows in a legacy encryption format')
        ->doesntExpectOutputToContain('Restarting queue workers…')
        ->assertFailed();

    expect(config('outbound.encryption.should_accept_legacy'))->toBeFalse()
        ->and($secret->refresh()->getRawOriginal('secret'))->toBe($legacySecret)
        ->and(DB::table('outbound_encryption_cutovers')->count())->toBe(1);
});

test('upgrade stops before checking outbound or restarting queues when conversion fails', function () {
    fakeUpgradeProcesses();
    $endpoint = existingWebhook();
    DB::table('webhook_endpoint_secrets')->where('endpoint_id', $endpoint->id)->update(['secret' => 'unreadable']);

    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true, '--convert-legacy-outbound' => true])
        ->doesntExpectOutputToContain('Checking outbound webhooks…')
        ->doesntExpectOutputToContain('Restarting queue workers…')
        ->assertFailed();

    expect(config('outbound.encryption.should_accept_legacy'))->toBeFalse()
        ->and(DB::table('webhook_endpoint_secrets')->where('endpoint_id', $endpoint->id)->value('secret'))->toBe('unreadable');
});

test('upgrade rolls back the converted ciphertext and cutover record when the outbound check fails', function () {
    fakeUpgradeProcesses();
    $endpoint = existingWebhook();
    $secret = WebhookEndpointSecret::query()->where('endpoint_id', $endpoint->id)->sole();
    $legacySecret = storeLegacyOutboundSecret($secret);
    config(['outbound.webhooks.scope_column' => 'missing_scope_column']);

    $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true, '--convert-legacy-outbound' => true])
        ->expectsOutputToContain('Re-encrypted 1 rows of webhook_endpoint_secrets.secret.')
        ->expectsOutputToContain('outbound.webhooks.scope_column: column webhook_endpoints.missing_scope_column is missing.')
        ->doesntExpectOutputToContain('Restarting queue workers…')
        ->assertFailed();

    expect($secret->refresh()->getRawOriginal('secret'))->toBe($legacySecret)
        ->and(DB::table('outbound_encryption_cutovers')->exists())->toBeFalse();
});

test('outbound upgrade refuses a globally enabled legacy switch', function () {
    config(['outbound.encryption.should_accept_legacy' => true]);

    $this->artisan('signaculum:upgrade-outbound')
        ->expectsOutputToContain('Remove OUTBOUND_ACCEPT_LEGACY_ENCRYPTION')
        ->assertFailed();

    expect(DB::table('outbound_encryption_cutovers')->exists())->toBeFalse();
});

test('upgrade re-runs in a fresh process when the parent booted from a cached configuration', function () {
    $cachePath = upgradeFixtureConfigCachePath();
    file_put_contents($cachePath, "<?php return ['app' => ['env' => 'production']];\n");
    upgradePointConfigCacheAt($cachePath);
    $this->app->instance('config_loaded_from_cache', true);
    fakeUpgradeProcesses();

    try {
        $this->artisan(UpgradeCommand::class, [
            '--force' => true,
            '--no-migrate' => true,
            '--convert-legacy-outbound' => true,
        ])
            ->expectsOutputToContain('cleared it and continuing in a fresh process')
            ->assertSuccessful();
    } finally {
        upgradeForgetConfigCachePath($cachePath);
    }

    Process::assertRan(fn (PendingProcess $process): bool => upgradeIsChildCommand($process, 'signaculum:upgrade')
        && in_array('--convert-legacy-outbound', upgradeProcessArguments($process), true));
});

test('a cached upgrade shows the audit review step and warnings that its silent worker cannot relay', function () {
    $cachePath = upgradeFixtureConfigCachePath();
    file_put_contents($cachePath, "<?php return ['app' => ['env' => 'production']];\n");
    upgradePointConfigCacheAt($cachePath);
    $this->app->instance('config_loaded_from_cache', true);
    fakeUpgradeProcesses(auditReport: Process::result(
        '{"verified":2,"gaps":0,"historical_gaps":1,"breaks":{},"reviews":{"instance":[{"organisation_id":null,"first_position":1,"last_position":2,"predates_retention_floors":false}]},"warnings":["chain instance: 3 unsealed rows older than 65 minutes"]}',
        exitCode: 1,
    ));

    try {
        $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true])
            ->expectsOutputToContain('signaculum:upgrade exited 0.')
            ->expectsOutputToContain('Audit: chain instance: 3 unsealed rows older than 65 minutes')
            ->expectsOutputToContain('chain instance: seal positions 1-2')
            ->expectsOutputToContain("Qiick\\Audit\\Audit::acknowledgeHistoricalGaps(null, [1], '', \$reviewer);")
            ->assertSuccessful();
    } finally {
        upgradeForgetConfigCachePath($cachePath);
    }

    Process::assertRan(fn (PendingProcess $process): bool => upgradeIsChildCommand($process, 'audit:verify'));
});

test('a cached upgrade completes with exit 2 and prints the review step of a pending chain initialisation', function () {
    $cachePath = upgradeFixtureConfigCachePath();
    file_put_contents($cachePath, "<?php return ['app' => ['env' => 'production']];\n");
    upgradePointConfigCacheAt($cachePath);
    $this->app->instance('config_loaded_from_cache', true);
    fakeUpgradeProcesses(auditReport: Process::result(
        '{"verified":2,"gaps":0,"historical_gaps":0,"breaks":{},"reviews":{},"initialisations":{"instance":[{"organisation_id":null,"sequence":1,"created_at":"2026-12-31T10:00:00Z","is_acknowledged":false}],"org-1":[{"organisation_id":"org-1","sequence":1,"created_at":"2026-12-30T10:00:00Z","is_acknowledged":true}]},"starts":{},"warnings":["chain instance: chain evidence initialised at 2026-12-31T10:00:00Z (sequence 1) awaits review"]}',
        exitCode: 2,
    ));

    try {
        $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true])
            ->expectsOutputToContain('Audit: chain instance: chain evidence initialised at 2026-12-31T10:00:00Z (sequence 1) awaits review')
            ->expectsOutputToContain("Qiick\\Audit\\Audit::acknowledgeChainInitialisation(null, 1, '', \$reviewer);")
            ->doesntExpectOutputToContain("acknowledgeChainInitialisation('org-1'")
            ->assertSuccessful();
    } finally {
        upgradeForgetConfigCachePath($cachePath);
    }
});

test('a cached upgrade fails when the follow-up audit verification finds a break', function () {
    $cachePath = upgradeFixtureConfigCachePath();
    file_put_contents($cachePath, "<?php return ['app' => ['env' => 'production']];\n");
    upgradePointConfigCacheAt($cachePath);
    $this->app->instance('config_loaded_from_cache', true);
    fakeUpgradeProcesses(auditReport: Process::result(
        '{"verified":3,"gaps":0,"historical_gaps":0,"breaks":{"instance":"content hash mismatch at seal position 2"},"reviews":{},"warnings":[]}',
        exitCode: 1,
    ));

    try {
        $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true])
            ->expectsOutputToContain('signaculum:upgrade exited 0.')
            ->expectsOutputToContain('Audit chain instance: content hash mismatch at seal position 2')
            ->doesntExpectOutputToContain('acknowledgeHistoricalGaps')
            ->assertFailed();
    } finally {
        upgradeForgetConfigCachePath($cachePath);
    }
});

test('a cached upgrade fails with a diagnostic when the follow-up audit verification gives no report', function () {
    $cachePath = upgradeFixtureConfigCachePath();
    file_put_contents($cachePath, "<?php return ['app' => ['env' => 'production']];\n");
    upgradePointConfigCacheAt($cachePath);
    $this->app->instance('config_loaded_from_cache', true);
    fakeUpgradeProcesses(auditReport: Process::result('', 'PHP Fatal error: Allowed memory size exhausted', 255));

    try {
        $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true])
            ->expectsOutputToContain('The audit verification after the upgrade gave no usable report (exit 255). Run php artisan audit:verify yourself')
            ->assertFailed();
    } finally {
        upgradeForgetConfigCachePath($cachePath);
    }

    Process::assertRan(fn (PendingProcess $process): bool => upgradeIsChildCommand($process, 'audit:verify')
        && $process->timeout === UpgradeCommand::AUDIT_VERIFY_TIMEOUT_SECONDS);
});

test('a cached upgrade fails with a diagnostic when the follow-up audit verification times out', function () {
    $cachePath = upgradeFixtureConfigCachePath();
    file_put_contents($cachePath, "<?php return ['app' => ['env' => 'production']];\n");
    upgradePointConfigCacheAt($cachePath);
    $this->app->instance('config_loaded_from_cache', true);
    Process::preventStrayProcesses();
    Process::fake(function (PendingProcess $process): ProcessResult {
        if (upgradeIsChildCommand($process, 'audit:verify')) {
            throw new ProcessTimedOutException(new SymfonyProcessTimedOutException(new SymfonyProcess(['php']), SymfonyProcessTimedOutException::TYPE_GENERAL), Process::result(''));
        }

        return Process::result('');
    });

    try {
        $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true])
            ->expectsOutputToContain('gave no usable report (exit timeout after '.UpgradeCommand::AUDIT_VERIFY_TIMEOUT_SECONDS.' s). Run php artisan audit:verify yourself')
            ->assertFailed();
    } finally {
        upgradeForgetConfigCachePath($cachePath);
    }
});

test('a cached upgrade fails with a diagnostic when a signal kills the follow-up audit verification', function () {
    $cachePath = upgradeFixtureConfigCachePath();
    file_put_contents($cachePath, "<?php return ['app' => ['env' => 'production']];\n");
    upgradePointConfigCacheAt($cachePath);
    $this->app->instance('config_loaded_from_cache', true);
    Process::preventStrayProcesses();
    Process::fake(function (PendingProcess $process): ProcessResult {
        if (upgradeIsChildCommand($process, 'audit:verify')) {
            // A real child killed by SIGTERM, so Symfony raises its own ProcessSignaledException.
            (new SymfonyProcess(['sh', '-c', 'kill -TERM $$']))->run();
        }

        return Process::result('');
    });

    try {
        $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true])
            ->expectsOutputToContain('gave no usable report (exit signal 15). Run php artisan audit:verify yourself')
            ->assertFailed();
    } finally {
        upgradeForgetConfigCachePath($cachePath);
    }
});

test('the follow-up audit verification boots from the configuration files, never from a cache', function () {
    $cachePath = upgradeFixtureConfigCachePath();
    file_put_contents($cachePath, "<?php return ['app' => ['env' => 'production']];\n");
    upgradePointConfigCacheAt($cachePath);
    $this->app->instance('config_loaded_from_cache', true);
    fakeUpgradeProcesses();

    try {
        $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true])->assertSuccessful();
    } finally {
        upgradeForgetConfigCachePath($cachePath);
    }

    Process::assertRan(function (PendingProcess $process): bool {
        $bypass = $process->environment['APP_CONFIG_CACHE'] ?? null;

        return upgradeIsChildCommand($process, 'audit:verify')
            && is_string($bypass) && $bypass !== '' && ! file_exists($bypass)
            && ($process->environment[UpgradeCacheWorkflow::WORKER_ENVIRONMENT_VARIABLE] ?? null) === '1';
    });
});

test('a cached upgrade accepts a review-only audit report only with exit 1, a pending initialisation only with exit 2 and a clean report only with exit 0', function (int $exitCode, string $report) {
    $cachePath = upgradeFixtureConfigCachePath();
    file_put_contents($cachePath, "<?php return ['app' => ['env' => 'production']];\n");
    upgradePointConfigCacheAt($cachePath);
    $this->app->instance('config_loaded_from_cache', true);
    fakeUpgradeProcesses(auditReport: Process::result($report, exitCode: $exitCode));

    try {
        $this->artisan(UpgradeCommand::class, ['--force' => true, '--no-migrate' => true])
            ->expectsOutputToContain("gave no usable report (exit {$exitCode})")
            ->doesntExpectOutputToContain('acknowledgeHistoricalGaps')
            ->assertFailed();
    } finally {
        upgradeForgetConfigCachePath($cachePath);
    }
})->with([
    'reviews with exit 0' => [0, '{"verified":2,"gaps":0,"historical_gaps":1,"breaks":{},"reviews":{"instance":[{"organisation_id":null,"first_position":1,"last_position":2,"predates_retention_floors":false}]},"warnings":[]}'],
    'reviews with exit 2' => [2, '{"verified":2,"gaps":0,"historical_gaps":1,"breaks":{},"reviews":{"instance":[{"organisation_id":null,"first_position":1,"last_position":2,"predates_retention_floors":false}]},"warnings":[]}'],
    'breaks with exit 0' => [0, '{"verified":3,"gaps":0,"historical_gaps":0,"breaks":{"instance":"content hash mismatch"},"reviews":{},"warnings":[]}'],
    'no findings with exit 1' => [1, '{"verified":3,"gaps":0,"historical_gaps":0,"breaks":{},"reviews":{},"warnings":[]}'],
    'no findings with exit 2' => [2, '{"verified":3,"gaps":0,"historical_gaps":0,"breaks":{},"reviews":{},"initialisations":{},"warnings":[]}'],
    'pending initialisation with exit 0' => [0, '{"verified":3,"gaps":0,"historical_gaps":0,"breaks":{},"reviews":{},"initialisations":{"instance":[{"organisation_id":null,"sequence":1,"created_at":"2026-12-31T10:00:00Z","is_acknowledged":false}]},"warnings":[]}'],
]);

test('a cached-config --sync-upstream upgrade re-runs in an interactive process so preview and confirmation stay on the terminal', function () {
    $cachePath = upgradeFixtureConfigCachePath();
    file_put_contents($cachePath, "<?php return ['app' => ['env' => 'production']];\n");
    upgradePointConfigCacheAt($cachePath);
    $this->app->instance('config_loaded_from_cache', true);
    fakeUpgradeProcesses();

    try {
        $this->artisan(UpgradeCommand::class, [
            '--force' => true,
            '--no-migrate' => true,
            '--sync-upstream' => 'v1.0.0',
            '--yes' => true,
        ])
            ->expectsOutputToContain('cleared it and continuing in a fresh process')
            ->assertSuccessful();
    } finally {
        upgradeForgetConfigCachePath($cachePath);
    }

    Process::assertRan(fn (PendingProcess $process): bool => upgradeIsChildCommand($process, 'signaculum:upgrade')
        && in_array('--sync-upstream=v1.0.0', upgradeProcessArguments($process), true)
        && in_array('--yes', upgradeProcessArguments($process), true)
        && ! in_array('--no-interaction', upgradeProcessArguments($process), true));
});

test('upgrade worker refuses to migrate when it booted from a configuration cache', function () {
    $cachePath = upgradeFixtureConfigCachePath();
    file_put_contents($cachePath, "<?php return ['app' => ['env' => 'production']];\n");
    upgradePointConfigCacheAt($cachePath);
    $this->app->instance('config_loaded_from_cache', true);
    $_ENV['QIICK_UPGRADE_CACHE_WORKER'] = '1';
    fakeUpgradeProcesses();

    try {
        $this->artisan(UpgradeCommand::class, [
            '--force' => true,
            '--no-migrate' => true,
        ])
            ->expectsOutputToContain('worker booted from a configuration cache')
            ->assertFailed();
    } finally {
        unset($_ENV['QIICK_UPGRADE_CACHE_WORKER']);
        upgradeForgetConfigCachePath($cachePath);
    }
});

test('upgrade worker clears a stale cache and continues when it booted without one', function () {
    $_ENV['QIICK_UPGRADE_CACHE_WORKER'] = '1';
    fakeUpgradeProcesses();

    try {
        $this->artisan(UpgradeCommand::class, [
            '--force' => true,
            '--no-migrate' => true,
        ])
            ->expectsOutputToContain('Checking API keys…')
            ->assertSuccessful();
    } finally {
        unset($_ENV['QIICK_UPGRADE_CACHE_WORKER']);
    }

    Process::assertRan(fn (PendingProcess $process): bool => upgradeIsChildCommand($process, 'config:clear'));
});

test('upgrade refuses a cached environment that disagrees with the process target', function () {
    $cachePath = upgradeFixtureConfigCachePath();
    file_put_contents($cachePath, "<?php return ['app' => ['env' => 'production']];\n");
    upgradePointConfigCacheAt($cachePath);
    $this->app->instance('config_loaded_from_cache', true);

    $previousEnvironment = $_ENV['APP_ENV'] ?? null;
    $_ENV['APP_ENV'] = 'staging';
    $_SERVER['APP_ENV'] = 'staging';
    putenv('APP_ENV=staging');
    fakeUpgradeProcesses();

    try {
        $this->artisan(UpgradeCommand::class, [
            '--force' => true,
            '--no-migrate' => true,
        ])
            ->expectsOutputToContain('disagrees with the cached configuration')
            ->assertSuccessful();
    } finally {
        if ($previousEnvironment === null) {
            unset($_ENV['APP_ENV'], $_SERVER['APP_ENV']);
            putenv('APP_ENV');
        } else {
            $_ENV['APP_ENV'] = $previousEnvironment;
            $_SERVER['APP_ENV'] = $previousEnvironment;
            putenv('APP_ENV='.$previousEnvironment);
        }

        upgradeForgetConfigCachePath($cachePath);
    }
});

test('upgrade reports a configuration cache it cannot remove', function () {
    $root = sys_get_temp_dir().'/signaculum-upgrade-cache-'.bin2hex(random_bytes(6));
    mkdir($root, 0777, true);
    $cachePath = $root.'/config.php';
    file_put_contents($cachePath, "<?php return ['app' => ['env' => 'production']];\n");
    chmod($root, 0555);
    upgradePointConfigCacheAt($cachePath);
    fakeUpgradeProcesses();

    try {
        $this->artisan(UpgradeCommand::class, [
            '--force' => true,
            '--no-migrate' => true,
        ])
            ->expectsOutputToContain('Could not remove the configuration cache')
            ->assertFailed();
    } finally {
        chmod($root, 0755);
        upgradeForgetConfigCachePath($cachePath);
        rmdir($root);
    }
});

test('upgrade reports a failed config clear before migrating', function () {
    $cachePath = upgradeFixtureConfigCachePath();
    file_put_contents($cachePath, "<?php return ['app' => ['env' => 'testing']];\n");
    upgradePointConfigCacheAt($cachePath);

    Process::preventStrayProcesses();
    Process::fake(function (PendingProcess $process): ProcessResult {
        $arguments = upgradeProcessArguments($process);

        if (($arguments[2] ?? '') === 'config:clear') {
            return Process::result(errorOutput: 'clear failed', exitCode: 1);
        }

        if (($arguments[2] ?? '') === 'signaculum:upgrade') {
            return Process::result('');
        }

        throw new RuntimeException('Unexpected process: '.implode(' ', $arguments));
    });

    try {
        $this->artisan(UpgradeCommand::class, [
            '--force' => true,
            '--no-migrate' => true,
        ])
            ->expectsOutputToContain('config:clear failed')
            ->assertFailed();
    } finally {
        upgradeForgetConfigCachePath($cachePath);
    }
});

test('upgrade refuses to migrate when the configuration cache reappears while clearing', function () {
    $cachePath = upgradeFixtureConfigCachePath();
    file_put_contents($cachePath, "<?php return ['app' => ['env' => 'testing']];\n");
    upgradePointConfigCacheAt($cachePath);

    Process::preventStrayProcesses();
    Process::fake(function (PendingProcess $process) use ($cachePath): ProcessResult {
        $arguments = upgradeProcessArguments($process);

        if (($arguments[2] ?? '') === 'config:clear') {
            file_put_contents($cachePath, "<?php return ['app' => ['env' => 'production']];\n");

            return Process::result('');
        }

        throw new RuntimeException('Unexpected process: '.implode(' ', $arguments));
    });

    try {
        $this->artisan(UpgradeCommand::class, [
            '--force' => true,
            '--no-migrate' => true,
        ])
            ->expectsOutputToContain('configuration cache is still present')
            ->assertFailed();
    } finally {
        upgradeForgetConfigCachePath($cachePath);
    }
});

test('upgrade refuses to migrate when the final gate still sees a cached configuration', function () {
    $cachePath = upgradeFixtureConfigCachePath();
    upgradePointConfigCacheAt($cachePath);
    $test = $this;

    Process::preventStrayProcesses();
    Process::fake(function (PendingProcess $process) use ($test): ProcessResult {
        $arguments = upgradeProcessArguments($process);

        if (($arguments[2] ?? '') === 'config:clear') {
            $test->app->instance('config_loaded_from_cache', true);

            return Process::result('');
        }

        if (($arguments[2] ?? '') === 'signaculum:upgrade') {
            return Process::result('');
        }

        throw new RuntimeException('Unexpected process: '.implode(' ', $arguments));
    });

    try {
        $this->artisan(UpgradeCommand::class, [
            '--force' => true,
            '--no-migrate' => true,
        ])
            ->expectsOutputToContain('still has a cached configuration loaded')
            ->assertFailed();
    } finally {
        upgradeForgetConfigCachePath($cachePath);
    }
});

test('the final upgrade gate refuses a cache file that reappears and cannot be removed', function () {
    $root = sys_get_temp_dir().'/signaculum-upgrade-cache-'.bin2hex(random_bytes(6));
    mkdir($root, 0777, true);
    $cachePath = $root.'/config.php';
    file_put_contents($cachePath, "<?php return ['app' => ['env' => 'production']];\n");
    $this->app->instance('config_loaded_from_cache', false);
    chmod($root, 0555);

    try {
        $command = Artisan::all()['signaculum:upgrade'];
        $command->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput));
        $method = new ReflectionMethod($command, 'assertReadyToMigrateWithoutConfigurationCache');

        expect($method->invoke($command, $cachePath))->toBe(Command::FAILURE);
    } finally {
        chmod($root, 0755);
        @unlink($cachePath);
        rmdir($root);
    }
});

test('upgrade refuses --dry-run without --sync-upstream', function () {
    $this->artisan(UpgradeCommand::class, [
        '--dry-run' => true,
        '--no-migrate' => true,
    ])
        ->expectsOutputToContain('--dry-run requires --sync-upstream')
        ->assertFailed();
});

test('upgrade refuses --sync-upstream when this is not a git repository', function () {
    fakeUpgradeProcesses([
        'rev-parse --is-inside-work-tree' => Process::result(output: "false\n", exitCode: 128),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--dry-run' => true,
        '--no-migrate' => true,
    ])
        ->expectsOutputToContain('not a git repository')
        ->assertFailed();
});

test('upgrade dry-runs --sync-upstream without merging', function () {
    fakeUpgradeProcesses([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result("origin\nupstream\n"),
        'fetch --tags upstream' => Process::result(''),
        'rev-parse --verify refs/tags/v1.0.0' => Process::result("abc123\n"),
        'diff --name-status HEAD v1.0.0' => Process::result("M\tREADME.md\n"),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--dry-run' => true,
        '--no-migrate' => true,
    ])
        ->expectsOutputToContain('M	README.md')
        ->expectsOutputToContain('Dry-run only')
        ->assertSuccessful();

    Process::assertRanTimes(fn (PendingProcess $process): bool => implode(' ', upgradeGitArguments($process)) === 'merge --no-edit v1.0.0', 0);
});

test('upgrade refuses a dirty tree without --force', function () {
    fakeUpgradeProcesses([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(" M README.md\n"),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--no-migrate' => true,
    ])
        ->expectsOutputToContain('Git working tree is dirty')
        ->assertFailed();
});

test('upgrade refuses --sync-upstream with a dirty tree without --force', function () {
    fakeUpgradeProcesses([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(" M README.md\n"),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--dry-run' => true,
        '--no-migrate' => true,
    ])
        ->expectsOutputToContain('Git working tree is dirty')
        ->assertFailed();
});

test('upgrade reports a failed git fetch during --sync-upstream', function () {
    fakeUpgradeProcesses([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result("origin\nupstream\n"),
        'fetch --tags upstream' => Process::result(errorOutput: 'network down', exitCode: 1),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--dry-run' => true,
        '--no-migrate' => true,
    ])
        ->expectsOutputToContain('git fetch failed')
        ->assertFailed();
});

test('upgrade reports a missing tag after fetch', function () {
    fakeUpgradeProcesses([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result("origin\nupstream\n"),
        'fetch --tags upstream' => Process::result(''),
        'rev-parse --verify refs/tags/v9.9.9' => Process::result(errorOutput: 'not found', exitCode: 1),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v9.9.9',
        '--dry-run' => true,
        '--no-migrate' => true,
    ])
        ->expectsOutputToContain('Tag not found after fetch')
        ->assertFailed();
});

test('upgrade dry-run reports when HEAD already matches the tag', function () {
    fakeUpgradeProcesses([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result("origin\nupstream\n"),
        'fetch --tags upstream' => Process::result(''),
        'rev-parse --verify refs/tags/v1.0.0' => Process::result("abc123\n"),
        'diff --name-status HEAD v1.0.0' => Process::result(''),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--dry-run' => true,
        '--no-migrate' => true,
    ])
        ->expectsOutputToContain('No file differences')
        ->assertSuccessful();
});

test('upgrade adds the upstream remote when it is missing then merges with --yes', function () {
    fakeUpgradeProcesses([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result("origin\n"),
        'remote add upstream https://github.com/qiick-io/signaculum-core.git' => Process::result(''),
        'fetch --tags upstream' => Process::result(''),
        'rev-parse --verify refs/tags/v1.0.0' => Process::result("abc123\n"),
        'diff --name-status HEAD v1.0.0' => Process::result("M\tREADME.md\n"),
        'merge --no-edit v1.0.0' => Process::result(''),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--yes' => true,
        '--force' => true,
        '--no-migrate' => true,
    ])
        ->expectsOutputToContain('Synced tag v1.0.0')
        ->assertSuccessful();
});

test('upgrade reports a failed merge during --sync-upstream', function () {
    fakeUpgradeProcesses([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result("origin\nupstream\n"),
        'fetch --tags upstream' => Process::result(''),
        'rev-parse --verify refs/tags/v1.0.0' => Process::result("abc123\n"),
        'diff --name-status HEAD v1.0.0' => Process::result("M\tREADME.md\n"),
        'merge --no-edit v1.0.0' => Process::result(errorOutput: 'CONFLICT', exitCode: 1),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--yes' => true,
        '--force' => true,
        '--no-migrate' => true,
    ])
        ->expectsOutputToContain('Merge failed')
        ->assertFailed();
});

test('upgrade refuses --sync-upstream without a tag value', function () {
    $this->artisan('signaculum:upgrade', [
        '--sync-upstream' => '',
        '--force' => true,
        '--no-migrate' => true,
    ])
        ->expectsOutputToContain('Pass a release tag')
        ->assertFailed();
});

test('upgrade reports when git remotes cannot be listed', function () {
    fakeUpgradeProcesses([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result(errorOutput: 'denied', exitCode: 1),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--dry-run' => true,
        '--no-migrate' => true,
    ])
        ->expectsOutputToContain('Could not list git remotes')
        ->assertFailed();
});

test('upgrade reports when adding the upstream remote fails', function () {
    fakeUpgradeProcesses([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result("origin\n"),
        'remote add upstream https://github.com/qiick-io/signaculum-core.git' => Process::result(errorOutput: 'fail', exitCode: 1),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--dry-run' => true,
        '--no-migrate' => true,
    ])
        ->expectsOutputToContain('Failed to add the upstream remote')
        ->assertFailed();
});

test('upgrade reports when diff against the tag fails', function () {
    fakeUpgradeProcesses([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result("origin\nupstream\n"),
        'fetch --tags upstream' => Process::result(''),
        'rev-parse --verify refs/tags/v1.0.0' => Process::result("abc123\n"),
        'diff --name-status HEAD v1.0.0' => Process::result(errorOutput: 'bad object', exitCode: 1),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--dry-run' => true,
        '--no-migrate' => true,
    ])
        ->expectsOutputToContain('Could not diff HEAD')
        ->assertFailed();
});

test('a cache worker dry-run lists the files that --sync-upstream would change', function () {
    $_ENV['QIICK_UPGRADE_CACHE_WORKER'] = '1';
    fakeUpgradeProcesses([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result("origin\nupstream\n"),
        'fetch --tags upstream' => Process::result(''),
        'rev-parse --verify refs/tags/v1.0.0' => Process::result("abc123\n"),
        'diff --name-status HEAD v1.0.0' => Process::result("M\tREADME.md\n"),
    ]);

    try {
        $this->artisan(UpgradeCommand::class, [
            '--sync-upstream' => 'v1.0.0',
            '--dry-run' => true,
            '--no-migrate' => true,
        ])
            ->expectsOutputToContain('M	README.md')
            ->expectsOutputToContain('Dry-run only')
            ->assertSuccessful();
    } finally {
        unset($_ENV['QIICK_UPGRADE_CACHE_WORKER']);
    }
});

test('a cache worker asks for confirmation on stdin before merging --sync-upstream', function () {
    $_ENV['QIICK_UPGRADE_CACHE_WORKER'] = '1';
    fakeUpgradeProcesses([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result("origin\nupstream\n"),
        'fetch --tags upstream' => Process::result(''),
        'rev-parse --verify refs/tags/v1.0.0' => Process::result("abc123\n"),
        'diff --name-status HEAD v1.0.0' => Process::result("M\tREADME.md\n"),
    ]);

    try {
        $this->artisan(UpgradeCommand::class, [
            '--sync-upstream' => 'v1.0.0',
            '--force' => true,
            '--no-migrate' => true,
        ])
            ->expectsConfirmation('1 files will change. Continue?', 'no')
            ->expectsOutputToContain('Aborted')
            ->assertFailed();
    } finally {
        unset($_ENV['QIICK_UPGRADE_CACHE_WORKER']);
    }
});

test('a cache worker re-runs after --sync-upstream so migrate boots from the merged release', function () {
    $markerPath = config_path('upgrade-merge-marker.php');
    file_put_contents($markerPath, "<?php\n\ndeclare(strict_types=1);\n\nreturn ['value' => 'before'];\n");
    config(['upgrade-merge-marker.value' => 'before']);
    $_ENV['QIICK_UPGRADE_CACHE_WORKER'] = '1';

    Process::preventStrayProcesses();
    Process::fake(function (PendingProcess $process) use ($markerPath): ProcessResult {
        $arguments = upgradeProcessArguments($process);

        if (($arguments[0] ?? '') === 'git') {
            $gitCommand = implode(' ', array_slice($arguments, 1));

            return match ($gitCommand) {
                'rev-parse --is-inside-work-tree' => Process::result("true\n"),
                'status --porcelain' => Process::result(''),
                'remote' => Process::result("origin\nupstream\n"),
                'fetch --tags upstream' => Process::result(''),
                'rev-parse --verify refs/tags/v1.0.0' => Process::result("abc123\n"),
                'diff --name-status HEAD v1.0.0' => Process::result("M\tconfig/upgrade-merge-marker.php\n"),
                'merge --no-edit v1.0.0' => tap(Process::result(''), function () use ($markerPath): void {
                    file_put_contents($markerPath, "<?php\n\ndeclare(strict_types=1);\n\nreturn ['value' => 'after'];\n");
                }),
                default => throw new RuntimeException('Unexpected git invocation: git '.$gitCommand),
            };
        }

        if (($arguments[1] ?? '') === 'artisan' && in_array($arguments[2] ?? '', ['config:clear', 'signaculum:upgrade'], true)) {
            return Process::result('');
        }

        if (upgradeIsChildCommand($process, 'audit:verify')) {
            return Process::result('{"verified":0,"gaps":0,"historical_gaps":0,"breaks":{},"reviews":{},"warnings":[]}');
        }
        throw new RuntimeException('Unexpected process: '.implode(' ', $arguments));
    });

    try {
        $this->artisan(UpgradeCommand::class, [
            '--sync-upstream' => 'v1.0.0',
            '--yes' => true,
            '--force' => true,
            '--no-migrate' => true,
        ])
            ->expectsOutputToContain('Synced tag v1.0.0')
            ->doesntExpectOutputToContain('Checking API keys…')
            ->assertSuccessful();

        $mergedMarker = require $markerPath;

        // The merge process still holds the values it booted with; the child reads the file.
        expect(config('upgrade-merge-marker.value'))->toBe('before')
            ->and($mergedMarker['value'] ?? null)->toBe('after');
    } finally {
        unset($_ENV['QIICK_UPGRADE_CACHE_WORKER']);
        @unlink($markerPath);
    }

    Process::assertRan(fn (PendingProcess $process): bool => upgradeIsChildCommand($process, 'signaculum:upgrade')
        && ! in_array('--sync-upstream=v1.0.0', upgradeProcessArguments($process), true)
        && in_array('--force', upgradeProcessArguments($process), true)
        && in_array('--no-migrate', upgradeProcessArguments($process), true)
        && in_array('--no-interaction', upgradeProcessArguments($process), true)
        && $process->inheritStdio === false);
});

test('the upgrade lock stays held while the post-merge worker starts', function () {
    $_ENV['QIICK_UPGRADE_CACHE_WORKER'] = '1';
    $competingAcquisitionSucceeded = false;

    Process::preventStrayProcesses();
    Process::fake(function (PendingProcess $process) use (&$competingAcquisitionSucceeded): ProcessResult {
        $arguments = upgradeProcessArguments($process);

        if (($arguments[0] ?? '') === 'git') {
            $gitCommand = implode(' ', array_slice($arguments, 1));

            return match ($gitCommand) {
                'rev-parse --is-inside-work-tree' => Process::result("true\n"),
                'status --porcelain' => Process::result(''),
                'remote' => Process::result("origin\nupstream\n"),
                'fetch --tags upstream' => Process::result(''),
                'rev-parse --verify refs/tags/v1.0.0' => Process::result("abc123\n"),
                'diff --name-status HEAD v1.0.0' => Process::result("M\tREADME.md\n"),
                'merge --no-edit v1.0.0' => Process::result(''),
                default => throw new RuntimeException('Unexpected git invocation: git '.$gitCommand),
            };
        }

        if (($arguments[1] ?? '') === 'artisan' && ($arguments[2] ?? '') === 'config:clear') {
            return Process::result('');
        }

        if (upgradeIsChildCommand($process, 'signaculum:upgrade')) {
            $competingLock = Cache::lock(UpgradeCommand::LOCK_NAME, UpgradeCommand::LOCK_SECONDS);
            $competingAcquisitionSucceeded = $competingLock->get();

            if ($competingAcquisitionSucceeded) {
                $competingLock->release();
            }

            expect($process->environment[UpgradeCommand::LOCK_OWNER_ENVIRONMENT_VARIABLE] ?? null)->toBeString()->not->toBeEmpty();

            return Process::result('');
        }

        if (upgradeIsChildCommand($process, 'audit:verify')) {
            return Process::result('{"verified":0,"gaps":0,"historical_gaps":0,"breaks":{},"reviews":{},"warnings":[]}');
        }
        throw new RuntimeException('Unexpected process: '.implode(' ', $arguments));
    });

    try {
        $this->artisan(UpgradeCommand::class, [
            '--sync-upstream' => 'v1.0.0',
            '--yes' => true,
            '--force' => true,
            '--no-migrate' => true,
        ])->assertSuccessful();
    } finally {
        unset($_ENV['QIICK_UPGRADE_CACHE_WORKER']);
    }

    expect($competingAcquisitionSucceeded)->toBeFalse();
});

test('a post-merge cache worker restores the inherited upgrade lock', function () {
    fakeUpgradeProcesses();
    $heldLock = Cache::lock(UpgradeCommand::LOCK_NAME, UpgradeCommand::LOCK_SECONDS);
    expect($heldLock->get())->toBeTrue();
    $_ENV['QIICK_UPGRADE_CACHE_WORKER'] = '1';
    $_ENV[UpgradeCommand::LOCK_OWNER_ENVIRONMENT_VARIABLE] = $heldLock->owner();

    try {
        $this->artisan(UpgradeCommand::class, [
            '--force' => true,
            '--no-migrate' => true,
        ])
            ->expectsOutputToContain('Upgrade complete.')
            ->assertSuccessful();
    } finally {
        unset($_ENV['QIICK_UPGRADE_CACHE_WORKER'], $_ENV[UpgradeCommand::LOCK_OWNER_ENVIRONMENT_VARIABLE]);
        $heldLock->release();
    }
});

test('cached and uncached --no-interaction upgrades both decline a merge without --yes', function () {
    $gitMap = [
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result("origin\nupstream\n"),
        'fetch --tags upstream' => Process::result(''),
        'rev-parse --verify refs/tags/v1.0.0' => Process::result("abc123\n"),
        'diff --name-status HEAD v1.0.0' => Process::result("M\tREADME.md\n"),
        'merge --no-edit v1.0.0' => Process::result(''),
    ];

    fakeUpgradeProcesses($gitMap);
    expect(Artisan::call(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--force' => true,
        '--no-migrate' => true,
        '--no-interaction' => true,
    ]))->toBe(Command::FAILURE);
    Process::assertRanTimes(fn (PendingProcess $process): bool => implode(' ', upgradeGitArguments($process)) === 'merge --no-edit v1.0.0', 0);

    $cachePath = upgradeFixtureConfigCachePath();
    file_put_contents($cachePath, "<?php return ['app' => ['env' => 'production']];\n");
    upgradePointConfigCacheAt($cachePath);
    $this->app->instance('config_loaded_from_cache', true);
    fakeUpgradeProcesses();

    try {
        expect(Artisan::call(UpgradeCommand::class, [
            '--sync-upstream' => 'v1.0.0',
            '--force' => true,
            '--no-migrate' => true,
            '--no-interaction' => true,
        ]))->toBe(Command::SUCCESS)
            ->and(Artisan::output())->toContain('cleared it and continuing in a fresh process');
    } finally {
        upgradeForgetConfigCachePath($cachePath);
    }

    Process::assertRan(fn (PendingProcess $process): bool => upgradeIsChildCommand($process, 'signaculum:upgrade')
        && in_array('--sync-upstream=v1.0.0', upgradeProcessArguments($process), true)
        && in_array('--no-interaction', upgradeProcessArguments($process), true));

    $_ENV['QIICK_UPGRADE_CACHE_WORKER'] = '1';
    fakeUpgradeProcesses($gitMap);

    try {
        expect(Artisan::call(UpgradeCommand::class, [
            '--sync-upstream' => 'v1.0.0',
            '--force' => true,
            '--no-migrate' => true,
            '--no-interaction' => true,
        ]))->toBe(Command::FAILURE);
    } finally {
        unset($_ENV['QIICK_UPGRADE_CACHE_WORKER']);
    }

    Process::assertRanTimes(fn (PendingProcess $process): bool => implode(' ', upgradeGitArguments($process)) === 'merge --no-edit v1.0.0', 0);
});

test('the post-merge migration worker does not inherit stdio', function () {
    $_ENV['QIICK_UPGRADE_CACHE_WORKER'] = '1';
    fakeUpgradeProcesses([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result("origin\nupstream\n"),
        'fetch --tags upstream' => Process::result(''),
        'rev-parse --verify refs/tags/v1.0.0' => Process::result("abc123\n"),
        'diff --name-status HEAD v1.0.0' => Process::result("M\tREADME.md\n"),
        'merge --no-edit v1.0.0' => Process::result(''),
    ]);

    try {
        $this->artisan(UpgradeCommand::class, [
            '--sync-upstream' => 'v1.0.0',
            '--yes' => true,
            '--force' => true,
            '--no-migrate' => true,
        ])->assertSuccessful();
    } finally {
        unset($_ENV['QIICK_UPGRADE_CACHE_WORKER']);
    }

    Process::assertRan(fn (PendingProcess $process): bool => upgradeIsChildCommand($process, 'signaculum:upgrade')
        && $process->inheritStdio === false
        && ! in_array('--sync-upstream=v1.0.0', upgradeProcessArguments($process), true));
});

test('upgrade aborts the merge when the confirmation is declined', function () {
    fakeUpgradeProcesses([
        'rev-parse --is-inside-work-tree' => Process::result("true\n"),
        'status --porcelain' => Process::result(''),
        'remote' => Process::result("origin\nupstream\n"),
        'fetch --tags upstream' => Process::result(''),
        'rev-parse --verify refs/tags/v1.0.0' => Process::result("abc123\n"),
        'diff --name-status HEAD v1.0.0' => Process::result("M\tREADME.md\n"),
    ]);

    $this->artisan(UpgradeCommand::class, [
        '--sync-upstream' => 'v1.0.0',
        '--force' => true,
        '--no-migrate' => true,
    ])
        ->expectsConfirmation('1 files will change. Continue?', 'no')
        ->expectsOutputToContain('Aborted')
        ->assertFailed();
});

/**
 * Fakes both the git calls of `--sync-upstream` and the clear-first cache child processes.
 *
 * @param  array<string, ProcessResult>  $gitMap
 * @param  ProcessResult|null  $auditReport  the answer of a fresh `audit:verify --json`; clean by default
 */
function fakeUpgradeProcesses(array $gitMap = [], ?ProcessResult $auditReport = null): void
{
    Process::preventStrayProcesses();
    Process::fake(function (PendingProcess $process) use ($gitMap, $auditReport): ProcessResult {
        $arguments = upgradeProcessArguments($process);
        $binary = $arguments[0] ?? '';

        if ($binary === 'git') {
            $key = implode(' ', array_slice($arguments, 1));

            if (! array_key_exists($key, $gitMap)) {
                throw new RuntimeException('Unexpected git invocation: git '.$key);
            }

            return $gitMap[$key];
        }

        if (($arguments[1] ?? '') === 'artisan' && in_array($arguments[2] ?? '', ['config:clear', 'signaculum:upgrade'], true)) {
            return Process::result('');
        }

        if (($arguments[1] ?? '') === 'artisan' && ($arguments[2] ?? '') === 'audit:verify') {
            return $auditReport ?? Process::result('{"verified":0,"gaps":0,"historical_gaps":0,"breaks":{},"reviews":{},"warnings":[]}');
        }

        throw new RuntimeException('Unexpected process: '.implode(' ', $arguments));
    });
}

/**
 * True when the fake process is the given child Artisan step.
 */
function upgradeIsChildCommand(PendingProcess $process, string $command): bool
{
    $arguments = upgradeProcessArguments($process);

    return ($arguments[1] ?? '') === 'artisan' && ($arguments[2] ?? '') === $command;
}

/**
 * An install on laravel-audit before 1.0.0-rc.14 with four sealed entries, so without the evidence
 * table and retention digests. With an old purge, the two oldest entries left without a receipt.
 */
function sealedActivityBeforeEvidence(bool $hasOldPurge): void
{
    DB::table('activity_log')->delete();

    foreach (range(1, 4) as $index) {
        activity('default')->log("purge-history-{$index}");
    }

    DB::table('activity_log')->update(['created_at' => now('UTC')->subDays(400)]);
    Artisan::call('audit:seal');
    Schema::drop('audit_chain_evidence');
    Schema::table('activity_log', fn (Blueprint $table) => $table->dropColumn('retention_digest'));
    DB::table('migrations')->where('migration', '2026_12_27_000000_create_audit_chain_evidence_table')->delete();

    if ($hasOldPurge) {
        DB::table('activity_log')->orderBy('chain_position')->limit(2)->delete();
    }
}

/** Supplies an rc.5 fixture for the same secret while using the configured test key. */
function storeLegacyOutboundSecret(WebhookEndpointSecret $secret): string
{
    [, $cipher, $keyId] = explode(':', $secret->getRawOriginal('secret'), 4);
    $legacySecret = 'v1:'.$cipher.':'.$keyId.':'.Crypt::encryptString($secret->secret);
    DB::table($secret->getTable())->where('id', $secret->id)->update(['secret' => $legacySecret]);
    // An rc.5 database still holds legacy values when it migrates, so Outbound records no completed conversion.
    DB::table('webhook_encryption_conversions')->delete();

    return $legacySecret;
}

function upgradeFixtureConfigCachePath(): string
{
    return sys_get_temp_dir().'/signaculum-upgrade-config-'.bin2hex(random_bytes(6)).'.php';
}

/**
 * Points Laravel's cache path at a fixture file for one test (F35 worker cases).
 */
function upgradePointConfigCacheAt(string $path): void
{
    putenv('APP_CONFIG_CACHE='.$path);
    $_ENV['APP_CONFIG_CACHE'] = $path;
    $_SERVER['APP_CONFIG_CACHE'] = $path;
}

function upgradeForgetConfigCachePath(string $path): void
{
    putenv('APP_CONFIG_CACHE');
    unset($_ENV['APP_CONFIG_CACHE'], $_SERVER['APP_CONFIG_CACHE']);

    if (is_file($path)) {
        @unlink($path);
    }
}

/**
 * @return list<string>
 */
function upgradeGitArguments(PendingProcess $process): array
{
    return array_values(array_slice(upgradeProcessArguments($process), 1));
}

/**
 * @return list<string>
 */
function upgradeProcessArguments(PendingProcess $process): array
{
    $command = $process->command;

    if (is_string($command)) {
        return preg_split('/\s+/', trim($command)) ?: [];
    }

    return array_values($command);
}
