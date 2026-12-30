<?php

declare(strict_types=1);

use App\Models\UserGroup;

it('refuses permanent delete without the exact group name', function (string $confirmation): void {
    $this->actingAs(instanceAdmin());
    $group = UserGroup::factory()->create(['name' => 'Exact Name']);
    accessFixtureWrite($group, $group->delete(...));

    $this->delete(route('admin.groups.force-destroy', $group), [
        'confirmation' => $confirmation,
    ])->assertSessionHasErrors('confirmation');

    expect(UserGroup::query()->onlyTrashed()->whereKey($group->id)->exists())->toBeTrue();
})->with([
    'missing' => [''],
    'wrong case' => ['exact name'],
    'different name' => ['Other Name'],
    'leading space' => [' Exact Name'],
    'trailing space' => ['Exact Name '],
]);

it('refuses bulk permanent delete without the localized phrase for the live targets', function (): void {
    $this->actingAs(instanceAdmin());
    $groups = UserGroup::factory()->count(2)->create();

    foreach ($groups as $group) {
        accessFixtureWrite($group, $group->delete(...));
    }

    $this->post(route('admin.groups.bulk'), [
        'action' => 'force_delete',
        'ids' => $groups->pluck('public_id')->all(),
        'confirmation' => 'delete 1 permanently',
    ])->assertSessionHasErrors('confirmation');

    expect(UserGroup::query()->onlyTrashed()->whereIn('id', $groups->modelKeys())->count())->toBe(2);
});

it('refuses bulk permanent delete when the phrase has surrounding whitespace', function (string $confirmation): void {
    $this->actingAs(instanceAdmin());
    $groups = UserGroup::factory()->count(2)->create();

    foreach ($groups as $group) {
        accessFixtureWrite($group, $group->delete(...));
    }

    $this->post(route('admin.groups.bulk'), [
        'action' => 'force_delete',
        'ids' => $groups->pluck('public_id')->all(),
        'confirmation' => $confirmation,
    ])->assertSessionHasErrors('confirmation');

    expect(UserGroup::query()->onlyTrashed()->whereIn('id', $groups->modelKeys())->count())->toBe(2);
})->with([
    'leading space' => [' delete 2 permanently'],
    'trailing space' => ['delete 2 permanently '],
]);

it('refuses bulk permanent delete when a selected id is no longer trashed', function (): void {
    $this->actingAs(instanceAdmin());
    $trashed = UserGroup::factory()->create(['name' => 'Gone']);
    $active = UserGroup::factory()->create(['name' => 'Still Here']);
    accessFixtureWrite($trashed, $trashed->delete(...));

    $this->post(route('admin.groups.bulk'), [
        'action' => 'force_delete',
        'ids' => [$trashed->public_id, $active->public_id],
        'confirmation' => __('confirm_destructive.bulk_force_phrase', ['count' => 2]),
    ])->assertSessionHasErrors('ids');

    expect(UserGroup::query()->onlyTrashed()->whereKey($trashed->id)->exists())->toBeTrue()
        ->and(UserGroup::query()->whereKey($active->id)->exists())->toBeTrue();
});

it('permanently deletes when the confirmation matches', function (): void {
    $this->actingAs(instanceAdmin());
    $group = UserGroup::factory()->create(['name' => 'Exact Name']);
    accessFixtureWrite($group, $group->delete(...));

    $this->delete(route('admin.groups.force-destroy', $group), [
        'confirmation' => 'Exact Name',
    ])->assertRedirect();

    expect(UserGroup::withTrashed()->whereKey($group->id)->exists())->toBeFalse();
});
