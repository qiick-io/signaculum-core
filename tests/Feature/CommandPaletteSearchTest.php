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

it('rejects short search queries', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->getJson('/search?query=a')
        ->assertUnprocessable();
});
