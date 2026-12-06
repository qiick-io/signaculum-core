<?php

declare(strict_types=1);

use App\Enums\ApiKeyScopeEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use Illuminate\Support\Facades\Artisan;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Regression coverage for the Signaculum rows in the forms catalogue drift table:
 * Performance, Sidebar, Roles, Permissions, API key rate ceiling, Profile fields,
 * and password_policy alias (PasswordPolicyTest covers the alias expansion itself).
 */
beforeEach(function (): void {
    Artisan::call('signaculum:sync-permissions');
    $this->admin = User::factory()->instanceAdmin()->create();
});

it('shows the performance runtime status and flushes the permission cache', function () {
    $this->actingAs($this->admin)
        ->get(route('settings.performance.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/performance')
            ->has('status.cacheStore')
            ->has('status.queueConnection')
            ->has('status.appEnv')
            ->has('bootstrap.configCached'));

    $this->actingAs($this->admin)
        ->post(route('settings.performance.flush-permissions'))
        ->assertRedirect(route('settings.performance.edit'));
});

it('shows the fixed-sidebar exception page to instance admins', function () {
    $this->actingAs($this->admin)
        ->get(route('settings.sidebar.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('settings/sidebar'));
});

it('lists roles with their permissions on the settings roles page', function () {
    $this->actingAs($this->admin)
        ->get(route('settings.roles.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/roles')
            ->has('roles.data')
            ->where('roles.data', fn ($roles): bool => collect($roles)->pluck('name')->intersect([
                RoleEnum::Admin->value,
                RoleEnum::Reader->value,
                RoleEnum::SuperAdmin->value,
            ])->count() === 3)
            ->has('roles.data.0.id')
            ->has('roles.data.0.name')
            ->has('roles.data.0.organisation_id')
            ->has('roles.data.0.organisation_name')
            ->has('roles.data.0.permissions_count')
            ->has('roles.data.0.permissions'));
});

it('shows the organisation name for organisation-scoped roles', function () {
    $organisation = createOrganisationWithOwner($this->admin);
    $role = Role::query()->create([
        'name' => 'org-scoped-reader',
        'guard_name' => 'web',
        'organisation_id' => $organisation->id,
        'is_system' => false,
        'is_assignable' => true,
    ]);

    $this->actingAs($this->admin)
        ->get(route('settings.roles.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where(
                'roles.data',
                fn ($roles): bool => collect($roles)->contains(
                    fn ($row): bool => ($row['id'] ?? null) === $role->id
                        && ($row['organisation_id'] ?? null) === $organisation->id
                        && ($row['organisation_name'] ?? null) === $organisation->name,
                ),
            ));
});

it('lists permissions with roles on the settings permissions page', function () {
    $this->actingAs($this->admin)
        ->get(route('settings.permissions.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/permissions')
            ->has('permissions.data')
            ->where(
                'permissions.data',
                function (mixed $permissions): bool {
                    return collect($permissions)->pluck('name')->contains(PermissionEnum::CanManageSettings->value);
                },
            )
            ->has('permissions.data.0.id')
            ->has('permissions.data.0.name')
            ->has('permissions.data.0.resource')
            ->has('permissions.data.0.roles')
            ->has('permissions.data.0.guard_name'));
});

it('gates the new settings pages behind can-manage-settings', function () {
    $reader = User::factory()->create();

    $this->actingAs($reader)
        ->get(route('settings.performance.edit'))
        ->assertForbidden();

    $this->actingAs($reader)
        ->get(route('settings.sidebar.edit'))
        ->assertForbidden();

    $this->actingAs($reader)
        ->get(route('settings.roles.index'))
        ->assertForbidden();

    $this->actingAs($reader)
        ->get(route('settings.permissions.index'))
        ->assertForbidden();
});

it('still saves every previously existing profile field including username', function () {
    $user = User::factory()->create([
        'username' => 'before.name',
        'locale' => 'en',
        'timezone' => 'UTC',
    ]);

    $this->actingAs($user)
        ->patch(route('profile.update'), [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => $user->email,
            'username' => 'Ada.Lovelace',
            'locale' => 'it',
            'timezone' => 'Europe/Rome',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    $user->refresh();

    expect($user->first_name)->toBe('Ada')
        ->and($user->last_name)->toBe('Lovelace')
        ->and($user->username)->toBe('ada.lovelace')
        ->and($user->locale)->toBe('it')
        ->and($user->timezone)->toBe('Europe/Rome');
});

it('accepts a rate limit at the fleet ceiling and refuses above it', function () {
    $this->actingAs($this->admin)
        ->post(route('admin.api-keys.store'), [
            'name' => 'Ceiling',
            'scopes' => [ApiKeyScopeEnum::UsersRead->value],
            'expires_at' => apiKeyExpiryInput(),
            'rate_limit_per_minute' => 10000,
        ])
        ->assertSessionHasNoErrors();

    $this->actingAs($this->admin)
        ->postJson(route('admin.api-keys.store'), [
            'name' => 'Too high',
            'scopes' => [ApiKeyScopeEnum::UsersRead->value],
            'expires_at' => apiKeyExpiryInput(),
            'rate_limit_per_minute' => 10001,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['rate_limit_per_minute']);
});

it('keeps every discrete security field when saving authentication settings', function () {
    $payload = [
        'password_min_length' => 11,
        'password_require_mixed_case' => '1',
        'password_require_numbers' => '0',
        'password_require_symbols' => '1',
        'password_reject_compromised' => '0',
        'login_max_attempts' => 7,
        'login_lockout_threshold' => 9,
        'login_lockout_minutes' => 20,
        'two_factor_required' => '1',
        'email_code_login_enabled' => '1',
    ];

    $this->actingAs($this->admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->put(route('instance.security.update'), $payload)
        ->assertRedirect(route('instance.security.edit'));

    $settings = app(SettingsRepositoryService::class);

    expect($settings->passwordMinLength())->toBe(11)
        ->and($settings->requiresPasswordMixedCase())->toBeTrue()
        ->and($settings->requiresPasswordNumbers())->toBeFalse()
        ->and($settings->requiresPasswordSymbols())->toBeTrue()
        ->and($settings->rejectsCompromisedPasswords())->toBeFalse()
        ->and($settings->loginMaxAttempts())->toBe(7)
        ->and($settings->loginLockoutThreshold())->toBe(9)
        ->and($settings->loginLockoutMinutes())->toBe(20)
        ->and($settings->isTwoFactorRequired())->toBeTrue()
        ->and($settings->isEmailCodeLoginEnabled())->toBeTrue();
});
