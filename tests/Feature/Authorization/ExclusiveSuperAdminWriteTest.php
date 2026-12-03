<?php

declare(strict_types=1);

use App\Actions\DeactivateUserAction;
use App\Actions\SetInstanceAdminAction;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Validation\ValidationException;
use Qiick\Access\EffectivePermissionResolver;

/*
 * qiick/laravel-access 0.1.0-beta.3: super-admin stands alone. A holder of super-admin and another
 * role gets no bypass, so role and group writes go through ExclusiveSuperAdmin::write()
 * (SuperAdminGuardService::guardRoleWrite()), and a mixed holder never counts as the remaining
 * super-admin.
 */
beforeEach(function (): void {
    syncPermissions();
});

/** A super-admin who also holds the reader role directly: no bypass. */
function mixedSuperAdmin(): User
{
    $user = User::factory()->instanceAdmin()->create();
    accessFixtureWrite($user, fn () => $user->assignRole(RoleEnum::Reader->value));
    app(EffectivePermissionResolver::class)->forget();

    return $user;
}

it('does not count a mixed holder as the remaining super-admin', function (): void {
    $onlyEffective = User::factory()->instanceAdmin()->create();
    mixedSuperAdmin();

    expect(fn () => app(DeactivateUserAction::class)->execute($onlyEffective))->toThrow(ValidationException::class)
        ->and($onlyEffective->fresh()?->is_active)->toBeTrue();
});

it('refuses a group edit by a non-super-admin that restores withheld super-admin authority', function (): void {
    $admin = permissionAdmin();
    $holder = User::factory()->instanceAdmin()->create();
    $group = UserGroup::factory()->create(['name' => 'Readers']);
    accessFixtureWrite($group, fn () => $group->roles()->attach(Role::findByName(RoleEnum::Reader->value)->id));
    accessFixtureWrite($group, fn () => $group->users()->attach($holder->id));
    app(EffectivePermissionResolver::class)->forget();

    expect(app(EffectivePermissionResolver::class)->isSuperAdmin($holder))->toBeFalse();

    $this->actingAs($admin)
        ->put(route('admin.groups.update', $group), ['name' => 'Readers', 'description' => null, 'user_ids' => [], 'role_ids' => []]);

    app(EffectivePermissionResolver::class)->forget();

    expect($group->fresh()?->users()->pluck('users.id')->all())->toBe([$holder->id])
        ->and(app(EffectivePermissionResolver::class)->isSuperAdmin($holder->fresh()))->toBeFalse();
});

it('refuses a group whose roles combine super-admin with another role', function (): void {
    $actor = User::factory()->instanceAdmin()->create();

    $this->actingAs($actor)
        ->post(route('admin.groups.store'), [
            'name' => 'Mixed',
            'role_ids' => [Role::findByName(RoleEnum::SuperAdmin->value)->id, Role::findByName(RoleEnum::Reader->value)->id],
        ])
        ->assertSessionHasErrors('role_ids');

    expect(UserGroup::query()->where('name', 'Mixed')->exists())->toBeFalse();
});

it('refuses adding a super-admin to a group that grants another role', function (): void {
    $actor = User::factory()->instanceAdmin()->create();
    $otherSuperAdmin = User::factory()->instanceAdmin()->create();

    $this->actingAs($actor)
        ->post(route('admin.groups.store'), [
            'name' => 'Readers',
            'user_ids' => [$otherSuperAdmin->id],
            'role_ids' => [Role::findByName(RoleEnum::Reader->value)->id],
        ])
        ->assertSessionHasErrors('role_ids');

    expect(UserGroup::query()->where('name', 'Readers')->exists())->toBeFalse();
});

it('refuses promoting a user who holds another role', function (): void {
    $actor = User::factory()->instanceAdmin()->create();
    $reader = User::factory()->create();
    accessFixtureWrite($reader, fn () => $reader->assignRole(RoleEnum::Reader->value));

    expect(fn () => app(SetInstanceAdminAction::class)->execute($reader, true, $actor))->toThrow(ValidationException::class)
        ->and($reader->fresh()?->hasRole(RoleEnum::SuperAdmin->value))->toBeFalse();
});

it('keeps a mixed holder protected from an ordinary admin', function (): void {
    $admin = permissionAdmin();
    $holder = mixedSuperAdmin();
    sharedOrganisationFixture($admin, $holder);

    $this->actingAs($admin)
        ->put(route('admin.users.activation.update', $holder), ['is_active' => false])
        ->assertForbidden();

    expect($holder->fresh()?->is_active)->toBeTrue();
});
