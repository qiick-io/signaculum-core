<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\InstallEnvironmentGuardService;
use Database\Seeders\CreateSuperAdminSeeder;

/**
 * The development super-admin: `db:seed` never creates a known-credential account on a
 * server, and never one without a password set in `.env`.
 */
beforeEach(function (): void {
    config([
        'super_admin.email' => 'superadmin@example.com',
        'super_admin.password' => 'password',
        'super_admin.first_name' => 'Super',
        'super_admin.last_name' => 'Admin',
    ]);
});

it('creates no user when the seeder is run explicitly in production', function (string $password): void {
    app()->detectEnvironment(fn (): string => 'production');
    config(['super_admin.password' => $password]);

    $this->artisan('db:seed', ['--class' => CreateSuperAdminSeeder::class, '--force' => true])
        ->expectsOutputToContain('Skipped the initial super-admin')
        ->assertSuccessful();

    expect(User::query()->exists())->toBeFalse();
})->with(['password', 'correct-horse-battery-staple']);

it('creates no user locally while INITIAL_SUPER_ADMIN_PASSWORD is empty', function (?string $password): void {
    config(['super_admin.password' => $password]);

    $this->artisan('db:seed', ['--class' => CreateSuperAdminSeeder::class])->assertSuccessful();

    expect(User::query()->exists())->toBeFalse();
})->with(['empty' => [''], 'unset' => [null]]);

it('creates the super-admin in local with an Argon2id hash when the password meets the policy', function (): void {
    app()->detectEnvironment(fn (): string => 'local');
    app()->instance(InstallEnvironmentGuardService::RUNTIME_CONFIGURATION_BINDING, false);
    config(['super_admin.password' => 'local development passphrase']);

    $this->artisan('db:seed', ['--class' => CreateSuperAdminSeeder::class])->assertSuccessful();

    $user = User::query()->where('email', 'superadmin@example.com')->sole();

    expect($user->isSuperAdmin())->toBeTrue()
        ->and(password_get_info((string) $user->password)['algoName'])->toBe('argon2id');
});

it('skips the super-admin in local when the password breaks the policy or is a hash', function (string $password): void {
    app()->detectEnvironment(fn (): string => 'local');
    app()->instance(InstallEnvironmentGuardService::RUNTIME_CONFIGURATION_BINDING, false);
    config(['super_admin.password' => $password]);

    $this->artisan('db:seed', ['--class' => CreateSuperAdminSeeder::class])
        ->expectsOutputToContain('Skipped the initial super-admin')
        ->assertSuccessful();

    expect(User::query()->exists())->toBeFalse();
})->with([
    'known default' => ['password'],
    'too short' => ['fourteen chars'],
    'a bcrypt hash' => [password_hash('local development passphrase', PASSWORD_BCRYPT)],
]);

it('does not bootstrap an owner on a runtime-configured host with a development environment override', function (string $detectedEnvironment): void {
    app()->detectEnvironment(fn (): string => $detectedEnvironment);
    config(['app.env' => 'production']);
    app()->instance(InstallEnvironmentGuardService::RUNTIME_CONFIGURATION_BINDING, true);

    $this->artisan('db:seed', ['--class' => CreateSuperAdminSeeder::class])
        ->expectsOutputToContain('Skipped the initial super-admin')
        ->assertSuccessful();

    expect(User::query()->exists())->toBeFalse();
})->with(['local', 'testing']);
