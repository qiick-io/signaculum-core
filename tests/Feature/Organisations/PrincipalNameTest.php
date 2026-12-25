<?php

declare(strict_types=1);

use App\Models\Principal;
use App\Models\User;

/*
 * `principals.name` is a 255-character column that holds "first last". SQLite does not enforce the
 * length, so these tests read what is stored.
 */

beforeEach(function (): void {
    syncPermissions();
});

it('accepts first and last names that together fit the principal name, and no longer ones', function (): void {
    $user = User::factory()->create();
    $profile = ['email' => $user->email, 'locale' => 'en', 'timezone' => 'UTC'];
    $longest = str_repeat('é', User::NAME_PART_MAX_LENGTH);

    $this->actingAs($user)
        ->patch(route('profile.update'), [...$profile, 'first_name' => $longest.'é', 'last_name' => $longest.'é'])
        ->assertSessionHasErrors(['first_name', 'last_name']);
    $this->patch(route('profile.update'), [...$profile, 'first_name' => $longest, 'last_name' => $longest])
        ->assertSessionHasNoErrors();

    expect(mb_strlen($user->refresh()->name))->toBe(255);
});

it('cuts the principal name of an account with longer stored names', function (): void {
    $user = User::factory()->create(['first_name' => str_repeat('A', 200), 'last_name' => str_repeat('é', 200)]);

    sharedOrganisationFixture(User::factory()->create(), $user);

    expect(Principal::query()->where('user_id', $user->id)->sole()->name)->toBe(mb_substr($user->name, 0, 255));
});

it('renames the principals of a person with the person', function (): void {
    $user = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Byron']);
    sharedOrganisationFixture(User::factory()->create(), $user);

    $user->update(['last_name' => 'Lovelace']);

    expect(Principal::query()->where('user_id', $user->id)->sole()->name)->toBe('Ada Lovelace');
});
