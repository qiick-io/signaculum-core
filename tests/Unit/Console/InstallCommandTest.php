<?php

declare(strict_types=1);

use App\Console\Commands\InstallCommand;
use App\Models\User;
use App\Services\AccessTokenKeyService;
use App\Services\InstallEnvironmentGuardService;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use League\OAuth2\Server\CryptKey;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/*
 * Parallel workers each get their own database but share storage/, so one Passport key pair
 * serves them all. Deleting it here made token signing fail in whichever worker raced it (#144).
 * The installer therefore writes its keys into a directory of this file's own.
 *
 * The same holds for the files the installer writes (#176): `.env` is shared by every parallel
 * worker and by the developer's own checkout, and `database/database.sqlite` is the developer's
 * local data. Each test points the application's environment path at a directory of its own,
 * with a copy of `.env.example`, and the guard in afterEach() fails the test when the real
 * `.env`, `.env.example` or `database/database.sqlite` changed in any byte.
 */
beforeEach(function () {
    $this->passportKeyDirectory = sys_get_temp_dir().'/signaculum-install-keys-'.Str::uuid();
    File::ensureDirectoryExists($this->passportKeyDirectory);
    Passport::loadKeysFrom($this->passportKeyDirectory);

    $this->realInstallFileFingerprints = installFileFingerprints();

    $this->installDirectory = sys_get_temp_dir().'/signaculum-install-'.Str::uuid();
    File::ensureDirectoryExists($this->installDirectory);
    File::copy(base_path('.env.example'), $this->installDirectory.'/.env.example');
    app()->useEnvironmentPath($this->installDirectory);
    app()->instance(InstallEnvironmentGuardService::RUNTIME_CONFIGURATION_BINDING, false);
});

afterEach(function () {
    Passport::$keyPath = null;
    File::deleteDirectory($this->passportKeyDirectory);

    app()->useEnvironmentPath(base_path());
    File::deleteDirectory($this->installDirectory);
    clearInstallSqliteOverride();

    expect(installFileFingerprints())->toBe(
        $this->realInstallFileFingerprints,
        'The installer test changed a file of the real checkout (#176).',
    );
});

test('signaculum:install is registered', function () {
    expect(Artisan::all())->toHaveKey('signaculum:install');
});

test('install refuses production even with --force or a different environment option', function () {
    $productionEnvironment = "APP_ENV=\"production\" # managed\nAPP_KEY=\n";
    File::put(app()->environmentFilePath(), $productionEnvironment);

    $this->artisan(InstallCommand::class, ['--force' => true, '--env' => 'local'])
        ->expectsOutputToContain('Refusing to write .env')
        ->assertFailed();

    expect(File::get(app()->environmentFilePath()))->toBe($productionEnvironment);
});

test('an abbreviated install still refuses externally supplied configuration', function () {
    app()->instance(InstallEnvironmentGuardService::RUNTIME_CONFIGURATION_BINDING, true);

    $output = new BufferedOutput;
    $input = new ArrayInput(['command' => 'signaculum:inst', '--force' => true, '--no-interaction' => true]);

    expect(app(Kernel::class)->handle($input, $output))->toBe(1)
        ->and($output->fetch())->toContain('Refusing to write .env')
        ->and(File::exists(app()->environmentFilePath()))->toBeFalse();
});

test('the framework captures runtime settings before loading dot-env', function () {
    // PHPUnit provided the runtime APP_ENV and database settings, outside any .env file.
    $originalApplication = app();

    try {
        $application = require base_path('bootstrap/app.php');

        expect($application->make(InstallEnvironmentGuardService::RUNTIME_CONFIGURATION_BINDING))->toBeTrue();
    } finally {
        Container::setInstance($originalApplication);
    }
});

test('install refuses when .env.example is missing', function () {
    File::delete($this->installDirectory.'/.env.example');

    $this->artisan(InstallCommand::class, [
        '--force' => true,
        '--no-npm' => true,
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('.env.example is missing')
        ->assertFailed();
});

test('install refuses an existing .env without --force in non-interactive mode', function () {
    File::put(app()->environmentFilePath(), "APP_ENV=local\nAPP_KEY=base64:dGVzdA==\n");

    $this->artisan(InstallCommand::class, [
        '--no-npm' => true,
        '--no-interaction' => true,
    ])
        ->expectsOutputToContain('.env already exists')
        ->assertFailed();
});

test('install migrates sqlite and creates keys while deferring the owner to the browser', function (bool $hasNoOwnerOption) {
    $sqlitePath = useInstallSqliteDatabase($this->installDirectory);
    $options = ['--force' => true, '--no-npm' => true, '--no-interaction' => true];

    if ($hasNoOwnerOption) {
        $options['--no-owner'] = true;
    }

    $this->artisan(InstallCommand::class, $options)
        ->expectsOutputToContain('php artisan signaculum:setup-link')
        ->expectsOutputToContain('Install complete.')
        ->assertSuccessful();

    expect(Schema::connection('sqlite')->hasTable('users'))->toBeTrue()
        ->and(Schema::connection('sqlite')->hasTable('signing_keys'))->toBeTrue()
        ->and(DB::connection('sqlite')->table('users')->count())->toBe(0)
        ->and(DB::connection('sqlite')->table('signing_keys')->whereNull('retired_at')->count())->toBe(1)
        ->and(File::exists($this->passportKeyDirectory.'/oauth-private.key'))->toBeTrue()
        ->and(File::exists($this->passportKeyDirectory.'/oauth-public.key'))->toBeTrue()
        ->and(File::get(app()->environmentFilePath()))->toContain('APP_NAME=Signaculum')
        ->and(File::get(app()->environmentFilePath()))->toContain('DB_CONNECTION=sqlite')
        ->and(File::get(app()->environmentFilePath()))->toContain('DB_DATABASE='.$sqlitePath);

    $owner = User::factory()->create();

    $this->artisan(InstallCommand::class, $options)->assertSuccessful();

    expect(User::query()->sole()->id)->toBe($owner->id)
        ->and(DB::connection('sqlite')->table('signing_keys')->whereNull('retired_at')->count())->toBe(1);
})->with([false, true]);

test('install keeps a present Passport private key and restores only the public half', function (bool $isPublicKeyConfigured) {
    useInstallSqliteDatabase($this->installDirectory);
    $privateKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($privateKey, $privateKeyPem);
    File::put($this->passportKeyDirectory.'/oauth-private.key', $privateKeyPem);
    $kid = AccessTokenKeyService::kidFor($privateKeyPem);

    if ($isPublicKeyConfigured) {
        config(['passport.public_key' => openssl_pkey_get_details($privateKey)['key']]);
    }

    // A common server umask, which would leave a plain write world-readable (0644).
    $previousUmask = umask(0022);

    try {
        $this->artisan(InstallCommand::class, ['--force' => true, '--no-npm' => true, '--no-interaction' => true, '--no-owner' => true])
            ->assertSuccessful();
    } finally {
        umask($previousUmask);
    }

    expect(File::get($this->passportKeyDirectory.'/oauth-private.key'))->toBe($privateKeyPem)
        ->and(AccessTokenKeyService::kidFor(File::get($this->passportKeyDirectory.'/oauth-private.key')))->toBe($kid)
        ->and(File::exists($this->passportKeyDirectory.'/oauth-public.key'))->toBe(! $isPublicKeyConfigured);

    if (! $isPublicKeyConfigured) {
        expect(File::get($this->passportKeyDirectory.'/oauth-public.key'))->toBe(openssl_pkey_get_details($privateKey)['key']);
    }

    // Loaded through Passport's key loader with its permission check, as the app does.
    expect(Passport::$validateKeyPermissions)->toBeTrue()
        ->and(withKeyLoaderNoticesAsErrors(fn (): string => app(AccessTokenKeyService::class)->publicJwk()['kid']))->toBe($kid);
})->with(['public file lost' => false, 'public key from PASSPORT_PUBLIC_KEY' => true]);

test('the Docker entrypoint derives a lost public key from the private key without rotating it', function () {
    preg_match("/php -r '(.+)'\n/", File::get(base_path('docker/entrypoint.sh')), $matches);
    $privateKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($privateKey, $privateKeyPem);
    File::ensureDirectoryExists($this->passportKeyDirectory.'/storage');
    File::put($this->passportKeyDirectory.'/storage/oauth-private.key', $privateKeyPem);

    $previousUmask = umask(0022);

    try {
        $result = Process::path($this->passportKeyDirectory)->run([PHP_BINARY, '-r', $matches[1]]);
    } finally {
        umask($previousUmask);
    }

    $publicKeyPath = $this->passportKeyDirectory.'/storage/oauth-public.key';

    expect($result->successful())->toBeTrue()
        ->and(withKeyLoaderNoticesAsErrors(fn (): string => (new CryptKey('file://'.$publicKeyPath, null, true))->getKeyContents()))->toBe(openssl_pkey_get_details($privateKey)['key'])
        ->and(File::get($this->passportKeyDirectory.'/storage/oauth-private.key'))->toBe($privateKeyPem)
        ->and(File::get($this->passportKeyDirectory.'/storage/oauth-public.key'))->toBe(openssl_pkey_get_details($privateKey)['key']);
});

/**
 * League reports a key file with loose permissions as E_USER_NOTICE, which the running app
 * turns into an exception; PHPUnit's own handler would only record it.
 */
function withKeyLoaderNoticesAsErrors(Closure $callback): mixed
{
    set_error_handler(static fn (int $level, string $message): never => throw new ErrorException($message, 0, $level));

    try {
        return $callback();
    } finally {
        restore_error_handler();
    }
}

/**
 * Points a non-interactive install at an empty SQLite file inside the test's own directory.
 */
function useInstallSqliteDatabase(string $installDirectory): string
{
    $sqlitePath = $installDirectory.'/database.sqlite';
    File::put($sqlitePath, '');
    putenv("SIGNACULUM_INSTALL_SQLITE={$sqlitePath}");
    $_ENV['SIGNACULUM_INSTALL_SQLITE'] = $sqlitePath;
    $_SERVER['SIGNACULUM_INSTALL_SQLITE'] = $sqlitePath;

    return $sqlitePath;
}

function clearInstallSqliteOverride(): void
{
    putenv('SIGNACULUM_INSTALL_SQLITE');
    unset($_ENV['SIGNACULUM_INSTALL_SQLITE'], $_SERVER['SIGNACULUM_INSTALL_SQLITE']);
}

/**
 * A hash of each real checkout file the installer could write, or null when it does not exist.
 *
 * @return array<string, string|null>
 */
function installFileFingerprints(): array
{
    $fingerprints = [];

    foreach ([base_path('.env'), base_path('.env.example'), database_path('database.sqlite')] as $path) {
        $fingerprints[$path] = File::exists($path) ? hash_file('sha256', $path) : null;
    }

    return $fingerprints;
}

test('install env helpers escape values and apply mysql credentials', function () {
    $command = app(InstallCommand::class);
    $setEnv = new ReflectionMethod(InstallCommand::class, 'setEnv');
    $apply = new ReflectionMethod(InstallCommand::class, 'applyDatabaseCredentials');
    $unwrap = new ReflectionMethod(InstallCommand::class, 'unwrapEnvValue');
    $isValid = new ReflectionMethod(InstallCommand::class, 'isValidAppKey');

    $setEnv->setAccessible(true);
    $apply->setAccessible(true);
    $unwrap->setAccessible(true);
    $isValid->setAccessible(true);

    $env = "APP_NAME=Old\nDB_CONNECTION=sqlite\n";
    $env = $setEnv->invoke($command, $env, 'APP_NAME', 'Signaculum Core');
    $env = $apply->invoke($command, $env, 'mysql', [
        'host' => '127.0.0.1',
        'port' => '3306',
        'database' => 'signaculum',
        'username' => 'root',
        'password' => 's3cret "quote"',
    ]);

    expect($env)->toContain('APP_NAME="Signaculum Core"')
        ->and($env)->toContain('DB_HOST=127.0.0.1')
        ->and($env)->toContain('DB_DATABASE=signaculum')
        ->and($unwrap->invoke($command, '"hello\\"world"'))->toBe('hello"world')
        ->and($unwrap->invoke($command, "'plain'"))->toBe('plain')
        ->and($unwrap->invoke($command, 'bare'))->toBe('bare')
        ->and($isValid->invoke($command, 'base64:abc'))->toBeTrue()
        ->and($isValid->invoke($command, ''))->toBeFalse()
        ->and($apply->invoke($command, $env, 'sqlite', []))->toBe($env);
});

test('install helpers escape empty values and handle missing environment values', function () {
    $command = app(InstallCommand::class);
    $escape = new ReflectionMethod(InstallCommand::class, 'escapeEnvValue');
    $environmentValue = new ReflectionMethod(InstallCommand::class, 'environmentValue');

    $escape->setAccessible(true);
    $environmentValue->setAccessible(true);

    expect(File::exists(app()->environmentFilePath()))->toBeFalse()
        ->and($escape->invoke($command, ''))->toBe('""')
        ->and($escape->invoke($command, 'plain'))->toBe('plain')
        ->and($escape->invoke($command, 'hash#tag'))->toBe('"hash#tag"')
        ->and($environmentValue->invoke($command, 'SIGNACULUM_MISSING_KEY', 'fallback'))->toBe('fallback');
});

test('install builds a mysql process environment for child artisan calls', function () {
    config([
        'app.key' => 'base64:dGVzdGtleQ==',
        'database.connections.mysql' => [
            'host' => 'db.example',
            'port' => '3306',
            'database' => 'signaculum',
            'username' => 'signaculum',
            'password' => 'secret',
        ],
    ]);

    $command = app(InstallCommand::class);
    $method = new ReflectionMethod(InstallCommand::class, 'databaseProcessEnvironment');
    $method->setAccessible(true);

    $environment = $method->invoke($command, 'mysql');

    expect($environment)->toMatchArray([
        'DB_CONNECTION' => 'mysql',
        'DB_HOST' => 'db.example',
        'DB_PORT' => '3306',
        'DB_DATABASE' => 'signaculum',
        'DB_USERNAME' => 'signaculum',
        'DB_PASSWORD' => 'secret',
        'APP_KEY' => 'base64:dGVzdGtleQ==',
    ]);
});
