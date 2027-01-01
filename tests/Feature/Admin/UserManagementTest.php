<?php

declare(strict_types=1);

use App\Actions\SetInstanceAdminAction;
use App\Enums\RoleEnum;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\SuperAdminGuardService;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

/**
 * Admin users list and create/edit (#21). Activation toggles are out of scope here.
 */
function instanceAdminUser(array $attributes = []): User
{
    return User::factory()->instanceAdmin()->create($attributes);
}

/**
 * @return array<string, mixed>
 */
function userFormPayload(array $overrides = []): array
{
    return [
        'first_name' => 'Grace',
        'last_name' => 'Hopper',
        'email' => 'grace@example.com',
        'password' => 'correct-horse-battery',
        ...$overrides,
    ];
}

test('a non admin cannot open the users list or create users', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();

    $this->actingAs($user)->get(route('admin.users.index'))->assertForbidden();
    $this->actingAs($user)->post(route('admin.users.store'), userFormPayload())->assertForbidden();
    $this->actingAs($user)->put(route('admin.users.update', $other), userFormPayload([
        'email' => $other->email,
        'password' => '',
    ]))->assertForbidden();
});

test('an instance admin lists users with the inertia page', function () {
    $admin = instanceAdminUser(['first_name' => 'Ada', 'last_name' => 'Admin']);
    User::factory()->create(['first_name' => 'Bob', 'last_name' => 'User']);

    $this->actingAs($admin)->get(route('admin.users.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/users/index')
            ->has('users.data', 2)
            ->where('filters.status', null)
            ->has('users.data.0.roles')
            ->has('users.data.0.groups'));
});

test('directory queries stay bounded for members of a group without roles', function () {
    $admin = instanceAdminUser();
    $members = User::factory()->count(12)->create(['first_name' => 'Directory']);
    $group = UserGroup::factory()->create();
    accessFixtureWrite($group, fn () => $group->users()->attach($members->modelKeys()));

    $this->actingAs($admin);
    DB::enableQueryLog();

    try {
        $this->get(route('admin.users.index', ['search' => 'Directory']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('users.data', 12)
                ->where('users.data.0.groups.0.id', $group->public_id)
                ->where('users.data.0.groups.0.name', $group->name)
                ->where('users.data.0.is_instance_admin', false)
                ->where('users.data.0.can_impersonate', true));

        expect(count(DB::getQueryLog()))->toBeLessThan(35);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
});

test('the users list searches sorts filters and paginates', function () {
    $admin = instanceAdminUser(['first_name' => 'Zed', 'last_name' => 'Admin', 'email' => 'zed@example.com']);
    User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.com']);
    User::factory()->create(['first_name' => 'Alan', 'last_name' => 'Turing', 'email' => 'alan@example.com']);
    User::factory()->inactive()->create(['first_name' => 'Inactive', 'last_name' => 'Person', 'email' => 'off@example.com']);

    $this->actingAs($admin)->get(route('admin.users.index', [
        'search' => 'ada@',
        'sort' => 'name',
        'direction' => 'asc',
        'status' => 'active',
    ]))->assertInertia(fn (Assert $page) => $page
        ->has('users.data', 1)
        ->where('users.data.0.name', 'Ada Lovelace')
        ->where('filters.search', 'ada@')
        ->where('filters.sort', 'name')
        ->where('filters.direction', 'asc')
        ->where('filters.status', 'active'));

    $this->actingAs($admin)->get(route('admin.users.index', ['status' => 'deactivated']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('users.data', 1)
            ->where('users.data.0.email', 'off@example.com')
            ->where('filters.status', 'deactivated'));

    foreach (range(1, 8) as $index) {
        User::factory()->create([
            'first_name' => 'Zz',
            'last_name' => "User {$index}",
            'email' => "zz{$index}@example.com",
        ]);
    }

    $this->actingAs($admin)->get(route('admin.users.index', [
        'sort' => 'name',
        'direction' => 'asc',
        'per_page' => 10,
        'status' => 'active',
    ]))->assertInertia(fn (Assert $page) => $page
        ->has('users.data', 10)
        ->where('users.meta.per_page', 10)
        ->where('users.meta.last_page', 2));

    $this->actingAs($admin)->get(route('admin.users.index', ['per_page' => 7, 'status' => 'active']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('users.meta.per_page', 20));
});

test('an instance admin creates an active user who must verify their address', function () {
    Notification::fake();
    $admin = instanceAdminUser();

    $this->actingAs($admin)
        ->post(route('admin.users.store'), userFormPayload())
        ->assertRedirect(route('admin.users.index'));

    $user = User::query()->where('email', 'grace@example.com')->sole();

    expect($user->first_name)->toBe('Grace')
        ->and($user->last_name)->toBe('Hopper')
        ->and($user->hasVerifiedEmail())->toBeFalse()
        ->and($user->is_active)->toBeTrue()
        ->and($user->isSuperAdmin())->toBeFalse();
    Notification::assertSentToTimes($user, VerifyEmail::class, 1);
});

test('an instance admin can restore sign-in while the account still needs email verification', function () {
    Notification::fake();
    $user = User::factory()->unverified()->create();
    $password = 'a securely delivered password';

    $this->actingAs(instanceAdminUser())->put(route('admin.users.update', $user), userFormPayload([
        'email' => $user->email,
        'password' => $password,
    ]))->assertSessionHasNoErrors()->assertRedirect(route('admin.users.index'));

    $this->post(route('logout'))->assertRedirect();
    $this->post(route('login.store'), ['email' => $user->email, 'password' => $password])->assertRedirect();
    $this->assertAuthenticatedAs($user);
    $this->get(route('dashboard'))->assertRedirect(route('verification.notice'));
    $this->post(route('verification.send'))->assertRedirect();
    Notification::assertSentToTimes($user, VerifyEmail::class, 1);
});

test('creating a user validates email uniqueness and password', function () {
    $admin = instanceAdminUser();

    $this->actingAs($admin)
        ->post(route('admin.users.store'), userFormPayload([
            'email' => $admin->email,
            'password' => 'short',
        ]))
        ->assertSessionHasErrors(['email', 'password']);
});

test('an instance admin updates a user and keeps the password when empty', function () {
    $admin = instanceAdminUser();
    $user = User::factory()->create([
        'first_name' => 'Old',
        'last_name' => 'Name',
        'email' => 'old@example.com',
    ]);
    $password = $user->password;
    Notification::fake();

    $this->actingAs($admin)
        ->put(route('admin.users.update', $user), userFormPayload([
            'email' => 'new@example.com',
            'password' => '',
        ]))
        ->assertRedirect(route('admin.users.index'));

    $user->refresh();

    expect($user->name)->toBe('Grace Hopper')
        ->and($user->email)->toBe('new@example.com')
        ->and($user->hasVerifiedEmail())->toBeFalse()
        ->and($user->password)->toBe($password);
    Notification::assertSentToTimes($user, VerifyEmail::class, 1);
});

test('a guest is redirected to login from the users list', function () {
    $this->get(route('admin.users.index'))->assertRedirect(route('login'));
});

test('a deactivated super-admin still shows the role in the directory, so it can be revoked', function (): void {
    $admin = User::factory()->instanceAdmin()->create();
    $dormant = User::factory()->instanceAdmin()->create(['first_name' => 'Dormant', 'is_active' => false]);

    expect($dormant->isSuperAdmin())->toBeFalse();

    $this->actingAs($admin)
        ->get(route('admin.users.index', ['search' => 'Dormant']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('users.data', 1)
            ->where('users.data.0.is_active', false)
            ->where('users.data.0.is_instance_admin', true));

    app(SetInstanceAdminAction::class)->execute($dormant, false, $admin);

    expect($dormant->holdsSuperAdminRole())->toBeFalse();
});

test('revoking super-admin that comes from a group is refused and names the group', function (bool $isActive, bool $hasDirectRole): void {
    $admin = User::factory()->instanceAdmin()->create();
    $target = User::factory()->create(['is_active' => $isActive]);
    $group = UserGroup::factory()->create(['name' => 'Platform owners']);
    $superAdminRole = Role::findByName(RoleEnum::SuperAdmin->value);
    accessFixtureWrite($group, fn () => $group->roles()->attach($superAdminRole->id));
    accessFixtureWrite($group, fn () => $group->users()->attach($target->id));

    if ($hasDirectRole) {
        assignFixtureRole($target, $superAdminRole);
    }

    $this->actingAs($admin)
        ->from(route('admin.users.index'))
        ->put(route('admin.users.instance-admin.update', $target), ['is_instance_admin' => false])
        ->assertRedirect(route('admin.users.index'))
        ->assertSessionHasErrors(['user' => 'This user is a super-admin through a group (Platform owners). Remove them from the group, or remove the role from the group.'])
        ->assertInertiaFlashMissing('toast');

    expect($target->holdsSuperAdminRole())->toBeTrue()
        ->and($target->roles()->count())->toBe($hasDirectRole ? 1 : 0);
})->with([
    'deactivated, group only' => [false, false],
    'active, group only' => [true, false],
    'deactivated, group and direct' => [false, true],
]);

test('a group that does not grant super-admin now leaves the direct role revocable', function (array $window, bool $isGroupDeleted): void {
    $this->freezeSecond();
    $admin = User::factory()->instanceAdmin()->create();
    $target = User::factory()->instanceAdmin()->create();
    $group = UserGroup::factory()->create();
    accessFixtureWrite($group, fn () => $group->roles()->attach(Role::findByName(RoleEnum::SuperAdmin->value)->id));
    accessFixtureWrite($group, fn () => $group->users()->attach($target->id, array_map(
        static fn (int $days) => now()->addDays($days),
        $window,
    )));

    if ($isGroupDeleted) {
        accessFixtureWrite($group, $group->delete(...));
    }

    $this->actingAs($admin)
        ->put(route('admin.users.instance-admin.update', $target), ['is_instance_admin' => false])
        ->assertSessionHasNoErrors()
        ->assertInertiaFlash('toast.type', 'success');

    expect($target->holdsSuperAdminRole())->toBeFalse();
})->with([
    'scheduled membership' => [['starts_at' => 1], false],
    'expired membership' => [['starts_at' => -2, 'expires_at' => 0], false],
    'deleted group' => [[], true],
]);

test('a membership that starts now already counts as granting super-admin', function (): void {
    $this->freezeSecond();
    syncPermissions();
    $target = User::factory()->create();
    $group = UserGroup::factory()->create(['name' => 'Platform owners']);
    accessFixtureWrite($group, fn () => $group->roles()->attach(Role::findByName(RoleEnum::SuperAdmin->value)->id));
    accessFixtureWrite($group, fn () => $group->users()->attach($target->id, ['starts_at' => now(), 'expires_at' => now()->addDay()]));

    expect(app(SuperAdminGuardService::class)->superAdminGroupNames($target))->toBe(['Platform owners']);
});
