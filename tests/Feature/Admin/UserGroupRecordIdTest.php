<?php

declare(strict_types=1);

use App\Enums\OrganisationRoleEnum;
use App\Enums\RoleEnum;
use App\Models\Organisation;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Testing\TestResponse;

/*
 * Laravel's integer rule and global trimming accept forms of an id that a later intval()
 * reads as another record. Only a positive int or a canonical digit string is a record id.
 */
/** JSON as a client sends it: a whole float stays `5.0` instead of being encoded as `5`. */
function sendRecordIdJson(string $method, string $uri, array $data): TestResponse
{
    return test()->call($method, $uri, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], json_encode($data, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
}

dataset('unreadable record ids', [
    'true' => [fn (int $id): mixed => true],
    'whole float' => [fn (int $id): mixed => (float) $id],
    'fractional float' => [fn (int $id): mixed => $id + 0.5],
    'leading space' => [fn (int $id): mixed => " {$id}"],
    'trailing space' => [fn (int $id): mixed => "{$id} "],
    'trailing newline' => [fn (int $id): mixed => "{$id}\n"],
    'leading zero' => [fn (int $id): mixed => "0{$id}"],
    'decimal string' => [fn (int $id): mixed => "{$id}.0"],
    'exponent string' => [fn (int $id): mixed => "{$id}e0"],
    'nested array' => [fn (int $id): mixed => [$id]],
    'zero' => [fn (int $id): mixed => 0],
    'negative' => [fn (int $id): mixed => -$id],
    'whitespace only' => [fn (int $id): mixed => '   '],
    'empty string' => [fn (int $id): mixed => ''],
    'null' => [fn (int $id): mixed => null],
]);

beforeEach(function (): void {
    syncPermissions();
    $this->actingAs(instanceAdmin());
    $this->member = User::factory()->create();
    $this->role = Role::query()->where('is_assignable', true)->where('name', '!=', RoleEnum::SuperAdmin->value)->firstOrFail();
    $this->group = UserGroup::factory()->create(['is_instance' => true]);
});

it('refuses an unreadable id in each group field on create and update', function (Closure $form, string $field): void {
    $id = $field === 'user_ids' ? $this->member->id : $this->role->id;

    sendRecordIdJson('POST', route('admin.groups.store'), ['name' => 'Owners', $field => [$form($id)]])
        ->assertStatus(422)->assertJsonValidationErrors("{$field}.0");
    sendRecordIdJson('PUT', route('admin.groups.update', $this->group), ['name' => $this->group->name, $field => [$form($id)]])
        ->assertStatus(422)->assertJsonValidationErrors("{$field}.0");

    expect(UserGroup::query()->where('name', 'Owners')->exists())->toBeFalse()
        ->and($this->group->users()->count())->toBe(0)
        ->and($this->group->roles()->count())->toBe(0);
})->with('unreadable record ids')->with(['user_ids', 'role_ids']);

it('accepts a canonical digit string and an int as the same record', function (): void {
    sendRecordIdJson('POST', route('admin.groups.store'), [
        'name' => 'Owners',
        'user_ids' => [(string) $this->member->id],
        'role_ids' => [$this->role->id],
    ])->assertRedirect();

    $group = UserGroup::query()->where('name', 'Owners')->firstOrFail();

    expect($group->users()->pluck('users.id')->all())->toBe([$this->member->id])
        ->and($group->roles()->pluck('roles.id')->all())->toBe([$this->role->id]);
});

it('asks for identity confirmation only for a readable super-admin role id', function (): void {
    $superAdminId = Role::findByName(RoleEnum::SuperAdmin->value, 'web')->id;

    sendRecordIdJson('POST', route('admin.groups.store'), ['name' => 'Owners', 'role_ids' => [(string) $superAdminId]])
        ->assertStatus(423)->assertJsonPath('purpose', 'admin.groups.store');
    // Malformed input is no role change: the form request refuses it without a challenge first.
    sendRecordIdJson('POST', route('admin.groups.store'), ['name' => 'Owners', 'role_ids' => ["{$superAdminId}.0"]])
        ->assertStatus(422)->assertJsonValidationErrors('role_ids.0');
    sendRecordIdJson('PUT', route('admin.groups.update', $this->group), ['name' => $this->group->name, 'role_ids' => [(float) $superAdminId]])
        ->assertStatus(422)->assertJsonValidationErrors('role_ids.0');

    expect($this->group->roles()->count())->toBe(0);
});

it('answers malformed ids for a group that grants super-admin with a field error, not a challenge', function (string $field, Closure $payload, string $errorSuffix): void {
    $superAdminId = Role::findByName(RoleEnum::SuperAdmin->value, 'web')->id;
    accessFixtureWrite($this->group, fn () => $this->group->roles()->attach($superAdminId));
    $id = $field === 'user_ids' ? $this->member->id : $superAdminId;

    sendRecordIdJson('PUT', route('admin.groups.update', $this->group), ['name' => $this->group->name, $field => $payload($id)])
        ->assertStatus(422)->assertJsonValidationErrors($field.$errorSuffix);
    sendRecordIdJson('POST', route('admin.groups.store'), ['name' => 'Owners', $field => $payload($id)])
        ->assertStatus(422)->assertJsonValidationErrors($field.$errorSuffix);

    // A valid change to that group still needs confirmation.
    sendRecordIdJson('PUT', route('admin.groups.update', $this->group), ['name' => $this->group->name, $field => [$id]])
        ->assertStatus(423)->assertJsonPath('purpose', 'admin.groups.update');

    expect($this->group->roles()->pluck('roles.id')->all())->toBe([$superAdminId])
        ->and($this->group->users()->count())->toBe(0);
})->with(['user_ids', 'role_ids'])->with([
    'decimal entry' => [fn (int $id): mixed => ["{$id}.0"], '.0'],
    'whitespace entry' => [fn (int $id): mixed => ['   '], '.0'],
    'scalar digits' => [fn (int $id): mixed => (string) $id, ''],
    'scalar int' => [fn (int $id): mixed => $id, ''],
    'scalar text' => [fn (int $id): mixed => 'all', ''],
]);

it('refuses an empty or whitespace-only value in place of a list instead of clearing it', function (string $field): void {
    $id = $field === 'user_ids' ? $this->member->id : $this->role->id;
    accessFixtureWrite($this->group, fn () => $field === 'user_ids'
        ? $this->group->users()->attach($id)
        : $this->group->roles()->attach($id));

    foreach (['   ', ''] as $blank) {
        sendRecordIdJson('PUT', route('admin.groups.update', $this->group), ['name' => $this->group->name, $field => $blank])
            ->assertStatus(422)->assertJsonValidationErrors($field);
        sendRecordIdJson('POST', route('admin.groups.store'), ['name' => 'Owners', $field => $blank])
            ->assertStatus(422)->assertJsonValidationErrors($field);
    }

    $relation = $field === 'user_ids' ? $this->group->users() : $this->group->roles();

    expect($relation->count())->toBe(1)
        ->and(UserGroup::query()->where('name', 'Owners')->exists())->toBeFalse();
})->with(['user_ids', 'role_ids']);

it('clears a list sent as an empty array or null', function (string $field, mixed $clear): void {
    $id = $field === 'user_ids' ? $this->member->id : $this->role->id;
    accessFixtureWrite($this->group, fn () => $field === 'user_ids'
        ? $this->group->users()->attach($id)
        : $this->group->roles()->attach($id));

    sendRecordIdJson('PUT', route('admin.groups.update', $this->group), ['name' => $this->group->name, $field => $clear])
        ->assertRedirect();

    $relation = $field === 'user_ids' ? $this->group->users() : $this->group->roles();

    expect($relation->count())->toBe(0);
})->with(['user_ids', 'role_ids'])->with(['empty array' => [[]], 'null' => [null]]);

it('still asks for confirmation to restore a super-admin group whatever form fields come along', function (array $formFields): void {
    $superAdminId = Role::findByName(RoleEnum::SuperAdmin->value, 'web')->id;
    $this->delete(route('admin.groups.destroy', $this->group))->assertRedirect();
    accessFixtureWrite($this->group, fn () => $this->group->roles()->attach($superAdminId));

    sendRecordIdJson('POST', route('admin.groups.restore', $this->group), $formFields)
        ->assertStatus(423)->assertJsonPath('purpose', 'admin.groups.restore');
    sendRecordIdJson('POST', route('admin.groups.bulk'), ['action' => 'restore', 'ids' => [$this->group->public_id], ...$formFields])
        ->assertStatus(423)->assertJsonPath('purpose', 'admin.groups.bulk');

    expect($this->group->fresh()->trashed())->toBeTrue();
})->with([
    'no form fields' => [[]],
    'malformed role list' => [['role_ids' => ['1.0']]],
    'scalar member list' => [['user_ids' => 'all']],
    'blank role entry' => [['role_ids' => ['   ']]],
]);

it('refuses an unreadable user id when adding an organisation member', function (Closure $form): void {
    $owner = User::factory()->create();
    $candidate = User::factory()->create();
    sharedOrganisationFixture($owner, $candidate);
    $organisation = Organisation::factory()->create();
    organisationMembershipFixture([
        'organisation_id' => $organisation->getKey(),
        'user_id' => $owner->getKey(),
        'roles' => [OrganisationRoleEnum::Owner->value],
    ]);

    $this->actingAs($owner);
    sendRecordIdJson('POST', route('organisations.members.store', $organisation), [
        'user_id' => $form($candidate->id),
        'roles' => [OrganisationRoleEnum::Member->value],
    ])
        ->assertStatus(422)->assertJsonValidationErrors('user_id');

    expect($organisation->memberships()->where('user_id', $candidate->id)->exists())->toBeFalse();
})->with('unreadable record ids');
