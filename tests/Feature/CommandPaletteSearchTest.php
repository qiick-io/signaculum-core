<?php

declare(strict_types=1);

use App\Models\Organisation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('searches organisations the signed-in user may open', function (): void {
    $user = User::factory()->create();
    $organisation = createOrganisationWithOwner($user, ['name' => 'Acme Labs']);
    Organisation::factory()->create(['name' => 'Acme Outside']);

    $this->actingAs($user)
        ->getJson('/search?query=Acme')
        ->assertOk()
        ->assertJsonFragment([
            'id' => 'organisations:'.$organisation->id,
            'label' => 'Acme Labs',
            'url' => '/organisations/'.$organisation->id,
        ])
        ->assertJsonCount(1, 'groups.0.items');
});

it('treats search punctuation literally inside the organisation perimeter', function (): void {
    $user = User::factory()->create();
    $literalMatch = createOrganisationWithOwner($user, ['name' => 'R&D_100%']);
    createOrganisationWithOwner($user, ['name' => 'R&D-100X']);

    $this->actingAs($user)
        ->getJson(route('search', ['query' => 'R&D_100%']))
        ->assertOk()
        ->assertJsonCount(1, 'groups.0.items')
        ->assertJsonPath('groups.0.items.0.id', 'organisations:'.$literalMatch->id);
});

it('keeps the user search inside the managed organisation perimeter', function (): void {
    $reader = permissionReader();
    User::factory()->create(['first_name' => 'DirectoryMatch']);

    $this->actingAs($reader)
        ->getJson(route('search', ['query' => 'DirectoryMatch']))
        ->assertOk()
        ->assertExactJson(['groups' => []]);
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
