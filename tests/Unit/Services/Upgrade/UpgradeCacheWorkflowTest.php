<?php

declare(strict_types=1);

use App\Services\Upgrade\ConfigurationCache;
use App\Services\Upgrade\UpgradeCacheWorkflow;

test('configuration cache purge removes the file and reports absence', function () {
    $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'signaculum-config-cache-'.bin2hex(random_bytes(6));
    mkdir($root, 0777, true);
    $cachePath = $root.DIRECTORY_SEPARATOR.'config.php';
    file_put_contents($cachePath, "<?php return ['app' => ['env' => 'testing']];\n");

    try {
        expect(ConfigurationCache::purge($cachePath))->toBeTrue()
            ->and(ConfigurationCache::isAbsent($cachePath))->toBeTrue();
    } finally {
        if (is_file($cachePath)) {
            @unlink($cachePath);
        }

        rmdir($root);
    }
});

test('configuration cache purge reports when the file cannot be removed', function () {
    $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'signaculum-config-cache-'.bin2hex(random_bytes(6));
    mkdir($root, 0777, true);
    $cachePath = $root.DIRECTORY_SEPARATOR.'config.php';
    file_put_contents($cachePath, "<?php return ['app' => ['env' => 'testing']];\n");
    chmod($root, 0555);

    try {
        expect(ConfigurationCache::purge($cachePath))->toBeFalse();
    } finally {
        chmod($root, 0755);

        if (is_file($cachePath)) {
            @unlink($cachePath);
        }

        rmdir($root);
    }
});

test('explicit cli environment accepts only a non-empty string value', function () {
    $withEnvironment = fn (string $option, bool $onlyParams): bool => $option === '--env' && $onlyParams;
    $withValue = fn (string $option, mixed $default, bool $onlyParams): mixed => $option === '--env' ? 'staging' : $default;
    $withEmptyValue = fn (string $option, mixed $default, bool $onlyParams): mixed => $option === '--env' ? '' : $default;

    expect(UpgradeCacheWorkflow::explicitCliEnvironment($withEnvironment, $withValue))->toBe('staging')
        ->and(UpgradeCacheWorkflow::explicitCliEnvironment($withEnvironment, $withEmptyValue))->toBeNull()
        ->and(UpgradeCacheWorkflow::explicitCliEnvironment(
            fn (string $option, bool $onlyParams): bool => false,
            $withValue,
        ))->toBeNull();
});

test('process environment rejects a scrubbed or non-string app env', function () {
    expect(UpgradeCacheWorkflow::processAppEnvironment(['APP_ENV' => 'production']))->toBe('production')
        ->and(UpgradeCacheWorkflow::processAppEnvironment(['APP_ENV' => false]))->toBeNull()
        ->and(UpgradeCacheWorkflow::processAppEnvironment(['APP_ENV' => 1]))->toBeNull();
});

test('target environment prefers the cli flag and never invents an environment', function () {
    expect(UpgradeCacheWorkflow::targetEnvironment('staging', 'production'))->toBe('staging')
        ->and(UpgradeCacheWorkflow::targetEnvironment(null, 'staging'))->toBe('staging')
        ->and(UpgradeCacheWorkflow::targetEnvironment('', ''))->toBeNull()
        ->and(UpgradeCacheWorkflow::targetEnvironment(null, null))->toBeNull();
});

test('environment disagreement requires both a target and a different cached name', function () {
    expect(UpgradeCacheWorkflow::environmentDisagrees('staging', 'production'))->toBeTrue()
        ->and(UpgradeCacheWorkflow::environmentDisagrees('staging', 'staging'))->toBeFalse()
        ->and(UpgradeCacheWorkflow::environmentDisagrees(null, 'production'))->toBeFalse()
        ->and(UpgradeCacheWorkflow::environmentDisagrees('staging', ''))->toBeFalse();
});

test('upgrade command forwards the target environment and requested boolean options', function () {
    $withTarget = UpgradeCacheWorkflow::buildUpgradeCommand(
        '/usr/bin/php',
        'demo:upgrade',
        ['force', 'no-migrate'],
        fn (string $option): bool => $option === 'force',
        'staging',
    );

    $withoutTarget = UpgradeCacheWorkflow::buildUpgradeCommand(
        '/usr/bin/php',
        'demo:upgrade',
        [],
        fn (string $option): bool => false,
        null,
    );

    expect($withTarget)->toBe(['/usr/bin/php', 'artisan', 'demo:upgrade', '--no-interaction', '--env=staging', '--force'])
        ->and($withoutTarget)->toBe(['/usr/bin/php', 'artisan', 'demo:upgrade', '--no-interaction']);
});

test('child environments keep an explicit target and scrub it when absent', function () {
    $worker = UpgradeCacheWorkflow::workerEnvironment('staging', ['CUSTOM' => 'kept']);
    $workerWithoutTarget = UpgradeCacheWorkflow::workerEnvironment(null);
    $clear = UpgradeCacheWorkflow::clearChildEnvironment('staging');
    $clearWithoutTarget = UpgradeCacheWorkflow::clearChildEnvironment(null);

    expect($worker)->toBe([
        'CUSTOM' => 'kept',
        UpgradeCacheWorkflow::WORKER_ENVIRONMENT_VARIABLE => '1',
        UpgradeCacheWorkflow::TARGET_ENVIRONMENT_VARIABLE => 'staging',
        'APP_ENV' => 'staging',
    ])
        ->and($workerWithoutTarget['APP_ENV'])->toBeFalse()
        ->and($workerWithoutTarget[UpgradeCacheWorkflow::TARGET_ENVIRONMENT_VARIABLE])->toBe('')
        ->and($clear)->toBe([
            UpgradeCacheWorkflow::TARGET_ENVIRONMENT_VARIABLE => 'staging',
            'APP_ENV' => 'staging',
        ])
        ->and($clearWithoutTarget['APP_ENV'])->toBeFalse();
});

test('cache worker flag accepts every truthy representation', function () {
    $name = UpgradeCacheWorkflow::WORKER_ENVIRONMENT_VARIABLE;

    expect(UpgradeCacheWorkflow::isCacheWorker([$name => '1']))->toBeTrue()
        ->and(UpgradeCacheWorkflow::isCacheWorker([$name => 1]))->toBeTrue()
        ->and(UpgradeCacheWorkflow::isCacheWorker([$name => true]))->toBeTrue()
        ->and(UpgradeCacheWorkflow::isCacheWorker([$name => '0']))->toBeFalse();
});

test('child exit codes are preserved or normalized to a failure', function () {
    expect(UpgradeCacheWorkflow::preserveExitCode(0))->toBe(0)
        ->and(UpgradeCacheWorkflow::preserveExitCode(42))->toBe(42)
        ->and(UpgradeCacheWorkflow::preserveExitCode(-1))->toBe(1);
});

test('config clear command never targets the cache with a rebuild', function () {
    expect(UpgradeCacheWorkflow::configClearCommand('/usr/bin/php', null))
        ->toBe(['/usr/bin/php', 'artisan', 'config:clear', '--no-interaction'])
        ->and(UpgradeCacheWorkflow::configClearCommand('/usr/bin/php', 'staging'))
        ->toBe(['/usr/bin/php', 'artisan', 'config:clear', '--no-interaction', '--env=staging'])
        ->and(method_exists(UpgradeCacheWorkflow::class, 'recacheCommands'))->toBeFalse();
});

test('valid upgrade wiring clears before migrate and restarts queues without rebuilding caches', function () {
    $handleBody = <<<'PHP'
        if (($exitCode = $this->beginUpgradeWithFreshConfiguration()) !== null) {
            return $exitCode;
        }
        $this->call('migrate');
        $this->call('api-keys:check');
        $this->call('optimize:clear');
        $this->call('queue:restart');
        return self::SUCCESS;
        PHP;

    expect(UpgradeCacheWorkflow::validateHandleWiring($handleBody))->toBe([]);
});

test('upgrade wiring rejects steps before the clear-first guard and any cache rebuild', function () {
    $handleBody = <<<'PHP'
        $this->call('migrate');
        $this->beginUpgradeWithFreshConfiguration();
        $this->call('queue:restart');
        $this->finishUpgradeConfigurationCache();
        $this->call('config:cache');
        $this->call('route:cache');
        $this->call('optimize');
        PHP;

    $errors = UpgradeCacheWorkflow::validateHandleWiring($handleBody);

    foreach ([
        'migrate before begin',
        'must return the beginUpgradeWithFreshConfiguration',
        'finishUpgradeConfigurationCache',
        'config:cache',
        'route/event/view caches',
        'in-process optimize',
    ] as $expected) {
        expect(array_filter($errors, static fn (string $error): bool => str_contains($error, $expected)))
            ->not->toBeEmpty("missing wiring error: {$expected}");
    }
});

test('upgrade wiring rejects a queue restart before the clear-first guard', function () {
    $handleBody = <<<'PHP'
        $this->call('queue:restart');
        if (($exitCode = $this->beginUpgradeWithFreshConfiguration()) !== null) {
            return $exitCode;
        }
        PHP;

    $errors = UpgradeCacheWorkflow::validateHandleWiring($handleBody);

    expect(array_filter($errors, static fn (string $error): bool => str_contains($error, 'queue:restart after')))
        ->not->toBeEmpty();
});

test('upgrade wiring rejects a missing clear-first guard and a missing queue restart', function () {
    $errors = UpgradeCacheWorkflow::validateHandleWiring('$this->call("migrate"); return self::SUCCESS;');

    expect(array_filter($errors, static fn (string $error): bool => str_contains($error, 'must call beginUpgradeWithFreshConfiguration')))
        ->not->toBeEmpty()
        ->and(array_filter($errors, static fn (string $error): bool => str_contains($error, 'queue:restart')))
        ->not->toBeEmpty();
});
