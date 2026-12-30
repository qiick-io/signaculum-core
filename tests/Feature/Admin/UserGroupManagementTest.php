<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Qiick\Access\EffectivePermissionResolver;
use Spatie\Permission\Models\Permission;

/**
 * Assign group-management permissions, creating missing permission rows when needed.
 *
 * @param  list<PermissionEnum>  $permissions
 */
function grantGroupPermissions(User $user, array $permissions): void
{
    $role = Role::query()->firstOrCreate([
        'name' => 'groups-manager',
        'guard_name' => 'web',
    ]);

    foreach ($permissions as $permission) {
        Permission::query()->firstOrCreate([
            'name' => $permission->value,
            'guard_name' => 'web',
        ]);
    }

    $role->syncPermissions(array_map(
        fn (PermissionEnum $permission): string => $permission->value,
        $permissions,
    ));
    assignFixtureRole($user, $role);
}

it('redirects guests away from user group routes', function (): void {
    $this->get(route('admin.groups.index'))->assertRedirect(route('login'));
});

it('refuses users without group permissions with 403', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->get(route('admin.groups.index'))->assertForbidden();
});

it('lists groups with search, pagination and member ids for authorized users', function (): void {
    $this->withoutVite();

    $user = User::factory()->create();
    $member = User::factory()->create();
    $organisation = sharedOrganisationFixture($user, $member);
    grantGroupPermissions($user, [PermissionEnum::CanShowGroups]);
    $this->actingAs($user);

    $editors = UserGroup::factory()->create(['organisation_id' => $organisation->id, 'is_instance' => false, 'name' => 'Editors']);
    accessFixtureWrite($editors, fn () => $editors->users()->sync([$member->id]));
    UserGroup::factory()->create(['organisation_id' => $organisation->id, 'is_instance' => false, 'name' => 'Support team']);

    $this->get(route('admin.groups.index', ['search' => 'editor']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/groups/index')
            ->has('groups.data', 1)
            ->where('groups.data.0.name', 'Editors')
            ->has('groups.data.0.roles')
            ->has('groups.data.0.user_ids', 1)
            ->where('groups.data.0.user_ids.0', $member->id)
            ->has('groups.data.0.users', 1)
            ->where('filters.search', 'editor')
            ->where('filters.trashed', false));
});

it('sorts the groups index by name, created_at and updated_at', function (): void {
    $this->withoutVite();

    $user = User::factory()->create();
    $organisation = sharedOrganisationFixture($user);
    grantGroupPermissions($user, [PermissionEnum::CanShowGroups]);
    $this->actingAs($user);

    $zebra = UserGroup::factory()->create(['organisation_id' => $organisation->id, 'is_instance' => false,
        'name' => 'Zebra',
        'updated_at' => now()->subDay(),
    ]);
    $alpha = UserGroup::factory()->create(['organisation_id' => $organisation->id, 'is_instance' => false,
        'name' => 'Alpha',
        'updated_at' => now(),
    ]);

    $this->get(route('admin.groups.index', [
        'sort' => 'name',
        'direction' => 'asc',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/groups/index')
            ->where('groups.data.0.id', $alpha->public_id)
            ->where('groups.data.1.id', $zebra->public_id)
            ->where('filters.sort', 'name')
            ->where('filters.direction', 'asc'));

    $this->get(route('admin.groups.index', [
        'sort' => 'updated_at',
        'direction' => 'desc',
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('groups.data.0.id', $alpha->public_id)
            ->where('filters.sort', 'updated_at')
            ->where('filters.direction', 'desc'));
});

it('creates, updates and soft-deletes groups with pivots', function (): void {
    $user = User::factory()->create();
    $member = User::factory()->create();
    $role = Role::query()->create([
        'name' => 'editor',
        'guard_name' => 'web',
        'is_assignable' => true,
    ]);

    sharedOrganisationFixture($user, $member);
    grantGroupPermissions($user, [
        PermissionEnum::CanShowGroups,
        PermissionEnum::CanCreateGroups,
        PermissionEnum::CanEditGroups,
        PermissionEnum::CanDeleteGroups,
    ]);
    $this->actingAs($user);

    $this->post(route('admin.groups.store'), [
        'name' => 'Content',
        'description' => 'Content editors',
        'user_ids' => [$member->id],
        'role_ids' => [$role->id],
    ])->assertRedirect(route('admin.groups.index'));

    $group = UserGroup::query()->where('name', 'Content')->first();
    expect($group)->not->toBeNull();
    expect($group->users()->pluck('users.id')->all())->toContain($member->id);
    expect($group->roles()->pluck('roles.id')->all())->toContain($role->id);

    $this->put(route('admin.groups.update', $group), [
        'name' => 'Content updated',
        'description' => 'Updated',
        'user_ids' => [],
        'role_ids' => [$role->id],
    ])->assertRedirect(route('admin.groups.index'));

    $group->refresh();
    expect($group->name)->toBe('Content updated');
    expect($group->users()->count())->toBe(0);

    $this->delete(route('admin.groups.destroy', $group))
        ->assertRedirect(route('admin.groups.index'));

    expect(UserGroup::query()->whereKey($group->id)->exists())->toBeFalse();
    expect(UserGroup::query()->onlyTrashed()->whereKey($group->id)->exists())->toBeTrue();
});

it('does not wipe members when updating a group without user_ids', function (): void {
    $actor = User::factory()->create();
    $member = User::factory()->create();
    $role = Role::query()->create([
        'name' => 'keep-role',
        'guard_name' => 'web',
        'is_assignable' => true,
    ]);

    $organisation = sharedOrganisationFixture($actor, $member);
    grantGroupPermissions($actor, [
        PermissionEnum::CanShowGroups,
        PermissionEnum::CanEditGroups,
    ]);
    $this->actingAs($actor);

    $group = UserGroup::factory()->create(['organisation_id' => $organisation->id, 'is_instance' => false,
        'name' => 'Stable',
        'description' => 'Before',
    ]);
    accessFixtureWrite($group, fn () => $group->users()->sync([$member->id]));
    accessFixtureWrite($group, fn () => $group->roles()->sync([$role->id]));

    $this->put(route('admin.groups.update', $group), [
        'name' => 'Stable',
        'description' => 'After',
    ])->assertRedirect(route('admin.groups.index'));

    $group->refresh();
    expect($group->description)->toBe('After')
        ->and($group->users()->pluck('users.id')->all())->toContain($member->id)
        ->and($group->roles()->pluck('roles.id')->all())->toContain($role->id);
});

it('restores and force-deletes soft-deleted groups', function (): void {
    $actor = User::factory()->create();
    $organisation = sharedOrganisationFixture($actor);
    grantGroupPermissions($actor, [
        PermissionEnum::CanShowGroups,
        PermissionEnum::CanDeleteGroups,
        PermissionEnum::CanRestoreGroups,
        PermissionEnum::CanForceDeleteGroups,
    ]);
    $this->actingAs($actor);

    $victim = UserGroup::factory()->create(['organisation_id' => $organisation->id, 'is_instance' => false, 'name' => 'Victim']);

    $this->delete(route('admin.groups.destroy', $victim))
        ->assertRedirect(route('admin.groups.index'));

    expect($victim->fresh()->trashed())->toBeTrue();

    $this->withoutVite();
    $this->get(route('admin.groups.index', ['trashed' => 1]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/groups/index')
            ->where('filters.trashed', true)
            ->has('groups.data', 1)
            ->where('groups.data.0.name', 'Victim'));

    $this->post(route('admin.groups.restore', $victim))
        ->assertRedirect(route('admin.groups.index', ['trashed' => 1]));

    expect($victim->fresh()->trashed())->toBeFalse();

    accessFixtureWrite($victim, $victim->delete(...));

    $this->delete(route('admin.groups.force-destroy', $victim), [
        'confirmation' => $victim->name,
    ])
        ->assertRedirect(route('admin.groups.index', ['trashed' => 1]));

    expect(UserGroup::query()->withTrashed()->find($victim->id))->toBeNull();
});

it('unions permissions from multiple group roles', function (): void {
    Permission::query()->firstOrCreate([
        'name' => PermissionEnum::CanShowGroups->value,
        'guard_name' => 'web',
    ]);
    Permission::query()->firstOrCreate([
        'name' => PermissionEnum::CanEditUsers->value,
        'guard_name' => 'web',
    ]);

    $showRole = Role::query()->create(['name' => 'group-show', 'guard_name' => 'web']);
    $showRole->givePermissionTo(PermissionEnum::CanShowGroups->value);

    $editRole = Role::query()->create(['name' => 'group-edit', 'guard_name' => 'web']);
    $editRole->givePermissionTo(PermissionEnum::CanEditUsers->value);

    $groupA = UserGroup::factory()->create(['name' => 'Group A']);
    accessFixtureWrite($groupA, fn () => $groupA->roles()->sync([$showRole->id]));

    $groupB = UserGroup::factory()->create(['name' => 'Group B']);
    accessFixtureWrite($groupB, fn () => $groupB->roles()->sync([$editRole->id]));

    $user = User::factory()->create();
    accessFixtureWrite($groupA, fn () => $groupA->users()->attach($user));
    accessFixtureWrite($groupB, fn () => $groupB->users()->attach($user));

    $resolver = app(EffectivePermissionResolver::class);

    expect($resolver->hasPermission($user, PermissionEnum::CanShowGroups->value))->toBeTrue();
    expect($resolver->hasPermission($user, PermissionEnum::CanEditUsers->value))->toBeTrue();
    expect($resolver->hasPermission($user, PermissionEnum::CanDeleteGroups->value))->toBeFalse();
});

it('returns json for group multi-select pickers', function (): void {
    $user = User::factory()->create();
    $organisation = sharedOrganisationFixture($user);
    grantGroupPermissions($user, [PermissionEnum::CanShowGroups]);
    $this->actingAs($user);

    $group = UserGroup::factory()->create(['organisation_id' => $organisation->id, 'is_instance' => false, 'name' => 'Picker Group']);

    $this->getJson(route('admin.groups.index', ['search' => 'Picker Group', 'per_page' => 20]))
        ->assertOk()
        ->assertJsonPath('data.0.id', $group->public_id)
        ->assertJsonPath('data.0.name', 'Picker Group');
});

it('refuses attaching the super-admin role unless the actor is a super-admin', function (): void {
    syncPermissions();

    $actor = User::factory()->create();
    sharedOrganisationFixture($actor);
    grantGroupPermissions($actor, [
        PermissionEnum::CanShowGroups,
        PermissionEnum::CanCreateGroups,
    ]);
    $this->actingAs($actor);

    $superAdminRole = Role::findByName(RoleEnum::SuperAdmin->value);

    $this->post(route('admin.groups.store'), [
        'name' => 'Owners',
        'role_ids' => [$superAdminRole->id],
    ])->assertSessionHasErrors('role_ids');

    expect(UserGroup::query()->where('name', 'Owners')->exists())->toBeFalse();
});

it('refuses group role and member ids that are not record ids', function (mixed $id): void {
    syncPermissions();

    $actor = User::factory()->create();
    sharedOrganisationFixture($actor);
    grantGroupPermissions($actor, [
        PermissionEnum::CanShowGroups,
        PermissionEnum::CanCreateGroups,
    ]);
    $this->actingAs($actor);

    // Laravel's integer rule alone accepts true, which the write would read as id 1.
    $this->postJson(route('admin.groups.store'), ['name' => 'Owners', 'role_ids' => [$id]])->assertStatus(422);
    $this->postJson(route('admin.groups.store'), ['name' => 'Owners', 'user_ids' => [$id]])->assertStatus(422);

    expect(UserGroup::query()->where('name', 'Owners')->exists())->toBeFalse();
})->with(['true' => [true], 'decimal string' => ['1.0'], 'nested array' => [[1]]]);

/*
 * The admin route group checks only `auth` and `verified`, so the policy call in
 * UserGroupController::destroy is the one authorization on a group deletion.
 */
it('refuses deleting a group without the delete permission', function (): void {
    $actor = User::factory()->create();
    $organisation = sharedOrganisationFixture($actor);
    grantGroupPermissions($actor, [PermissionEnum::CanShowGroups, PermissionEnum::CanEditGroups]);
    $group = UserGroup::factory()->create(['organisation_id' => $organisation->id, 'is_instance' => false]);

    $this->actingAs($actor)
        ->delete(route('admin.groups.destroy', $group))
        ->assertForbidden();

    expect($group->fresh()->trashed())->toBeFalse();
});

it('refuses a delegated group manager deleting a group that grants super-admin', function (): void {
    $actor = User::factory()->create();
    grantGroupPermissions($actor, [PermissionEnum::CanShowGroups, PermissionEnum::CanDeleteGroups]);
    $owners = UserGroup::factory()->create();
    $instanceMember = User::factory()->instanceAdmin()->create();
    accessFixtureWrite($owners, fn () => $owners->users()->attach($instanceMember));
    accessFixtureWrite($owners, fn () => $owners->roles()->attach(Role::findByName(RoleEnum::SuperAdmin->value)));
    app(EffectivePermissionResolver::class)->forget();

    $this->actingAs($actor)
        ->delete(route('admin.groups.destroy', $owners))
        ->assertForbidden();

    expect($owners->fresh()->trashed())->toBeFalse();
});

it('answers 404 for a group route without a UUID', function (): void {
    $this->actingAs(instanceAdmin());
    $group = UserGroup::factory()->create();

    foreach (['abc', $group->id] as $groupId) {
        $this->post(route('admin.groups.restore', $groupId))->assertNotFound();
        $this->delete(route('admin.groups.force-destroy', $groupId))->assertNotFound();
        $this->put(route('admin.groups.update', $groupId), ['name' => 'Renamed'])->assertNotFound();
        $this->delete(route('admin.groups.destroy', $groupId))->assertNotFound();
    }

    $this->postJson(route('admin.groups.bulk'), ['action' => 'force_delete', 'ids' => [$group->id]])
        ->assertJsonValidationErrors('ids.0');
});

it('refuses restore and force-delete before looking the group up', function (): void {
    $this->actingAs(User::factory()->create());

    // The same 403 whether the trashed group exists or not: no oracle on group ids.
    $trashed = UserGroup::factory()->create();
    accessFixtureWrite($trashed, $trashed->delete(...));

    foreach ([$trashed->public_id, Str::uuid7()->toString()] as $groupId) {
        $this->post(route('admin.groups.restore', $groupId))->assertForbidden();
        $this->delete(route('admin.groups.force-destroy', $groupId))->assertForbidden();
    }
});

it('authorizes every group of a bulk action before confirmation or touching any', function (): void {
    $actor = User::factory()->create();
    $organisation = sharedOrganisationFixture($actor);
    grantGroupPermissions($actor, [PermissionEnum::CanShowGroups, PermissionEnum::CanForceDeleteGroups]);
    $plain = UserGroup::factory()->create(['organisation_id' => $organisation->id, 'is_instance' => false]);
    $owners = UserGroup::factory()->create();
    $instanceMember = User::factory()->instanceAdmin()->create();
    accessFixtureWrite($owners, fn () => $owners->users()->attach($instanceMember));
    accessFixtureWrite($owners, fn () => $owners->roles()->attach(Role::findByName(RoleEnum::SuperAdmin->value)));
    accessFixtureWrite($plain, $plain->delete(...));
    accessFixtureWrite($owners, $owners->delete(...));
    app(EffectivePermissionResolver::class)->forget();

    $ids = [$plain->public_id, $owners->public_id];
    $confirmationPayloads = [
        ['confirmation' => __('confirm_destructive.bulk_force_phrase', ['count' => 2])],
        [],
        ['confirmation' => 'delete 1 permanently'],
    ];

    foreach ($confirmationPayloads as $confirmationPayload) {
        $this->actingAs($actor)
            ->post(route('admin.groups.bulk'), [
                'action' => 'force_delete',
                'ids' => $ids,
                ...$confirmationPayload,
            ])
            ->assertForbidden();
    }

    expect(UserGroup::onlyTrashed()->whereIn('public_id', $ids)->count())->toBe(2);
});

it('force-deletes in bulk with the force-delete permission alone', function (): void {
    $actor = User::factory()->create();
    $organisation = sharedOrganisationFixture($actor);
    grantGroupPermissions($actor, [PermissionEnum::CanShowGroups, PermissionEnum::CanForceDeleteGroups]);
    $groups = UserGroup::factory()->count(2)->create(['organisation_id' => $organisation->id, 'is_instance' => false]);
    $groups->each(fn (UserGroup $group) => accessFixtureWrite($group, $group->delete(...)));

    $this->actingAs($actor)
        ->post(route('admin.groups.bulk'), [
            'action' => 'force_delete',
            'ids' => $groups->pluck('public_id')->all(),
            'confirmation' => __('confirm_destructive.bulk_force_phrase', ['count' => 2]),
        ])
        ->assertRedirect(route('admin.groups.index', ['trashed' => 1]));

    expect(UserGroup::withTrashed()->whereKey($groups->modelKeys())->exists())->toBeFalse();
});

it('rolls a bulk action back when one group fails half way', function (): void {
    $this->withoutExceptionHandling();
    $this->actingAs(instanceAdmin());
    [$first, $second] = UserGroup::factory()->count(2)->create()->all();
    accessFixtureWrite($first, $first->delete(...));
    accessFixtureWrite($second, $second->delete(...));

    UserGroup::forceDeleting(function (UserGroup $group) use ($second): void {
        if ($group->is($second)) {
            throw new RuntimeException('Simulated failure on the second group.');
        }
    });

    expect(fn () => $this->post(route('admin.groups.bulk'), [
        'action' => 'force_delete',
        'ids' => [$first->public_id, $second->public_id],
        'confirmation' => __('confirm_destructive.bulk_force_phrase', ['count' => 2]),
    ]))
        ->toThrow(RuntimeException::class);

    expect(UserGroup::onlyTrashed()->whereKey([$first->getKey(), $second->getKey()])->count())->toBe(2);
});
