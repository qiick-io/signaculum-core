<?php

declare(strict_types=1);

use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('searches organisations the signed-in user may open', function (): void {
    $user = User::factory()->create();
    $organisation = Organization::factory()->create(['name' => 'Acme Labs']);

    $this->actingAs($user)
        ->getJson('/search?query=Acme')
        ->assertOk()
        ->assertJsonFragment([
            'id' => 'organisations:'.$organisation->slug,
            'label' => 'Acme Labs',
            'url' => '/organizations/'.$organisation->slug,
        ]);
});

it('searches users when the caller may show them', function (): void {
    $admin = instanceAdmin();
    $match = User::factory()->create([
        'first_name' => 'Zelda',
        'last_name' => 'Searchable',
        'email' => 'zelda.searchable@example.test',
    ]);

    $this->actingAs($admin)
        ->getJson('/search?query=Zelda')
        ->assertOk()
        ->assertJsonFragment([
            'id' => 'users:'.$match->subject,
            'label' => 'Zelda Searchable',
            'url' => '/admin/users?search='.rawurlencode($match->email),
            'description' => $match->email,
        ]);
});

it('omits the users group when the caller cannot show users', function (): void {
    $user = User::factory()->create();
    User::factory()->create([
        'first_name' => 'Hidden',
        'email' => 'hidden.user@example.test',
    ]);

    $this->actingAs($user)
        ->getJson('/search?query=Hidden')
        ->assertOk()
        ->assertJsonMissing([
            'type' => 'users',
        ]);
});

it('returns empty groups when nothing matches', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->getJson('/search?query=ZzNoMatch')
        ->assertOk()
        ->assertExactJson(['groups' => []]);
});

it('rejects short search queries', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->getJson('/search?query=a')
        ->assertUnprocessable();
});

it('requires authentication', function (): void {
    $this->getJson('/search?query=Acme')
        ->assertUnauthorized();
});
