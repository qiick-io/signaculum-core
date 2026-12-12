<?php

declare(strict_types=1);

use App\Enums\ApiKeyScopeEnum;
use App\Models\Organisation;
use App\Models\User;

/**
 * RFC 8288 `Link` on the paginated Admin API lists, built on APP_URL and the list's own filters.
 */
it('links the users pages on APP_URL, keeps the filters and drops other query parameters and the request host', function (): void {
    config(['app.url' => 'https://id.example.test']);
    ['plain' => $plain] = adminApiKey([ApiKeyScopeEnum::UsersRead->value]);
    User::factory()->count(2)->create();

    $response = $this->withToken($plain)
        ->getJson('https://spoofed.example.test/api/v1/users?per_page=1&sort=email&direction=asc&token=secret&page=2')
        ->assertOk();

    expect($response->headers->get('Link'))->toBe(
        '<https://id.example.test/api/v1/users?per_page=1&sort=email&direction=asc&page=1>; rel="first", '
        .'<https://id.example.test/api/v1/users?per_page=1&sort=email&direction=asc&page=1>; rel="prev", '
        .'<https://id.example.test/api/v1/users?per_page=1&sort=email&direction=asc&page=3>; rel="next", '
        .'<https://id.example.test/api/v1/users?per_page=1&sort=email&direction=asc&page=3>; rel="last"'
    )->and($response->json('meta.total'))->toBe(3);
});

it('links the organisations and applications pages', function (): void {
    config(['app.url' => 'https://id.example.test']);
    ['plain' => $plain] = adminApiKey([ApiKeyScopeEnum::OrganisationsRead->value, ApiKeyScopeEnum::ApplicationsRead->value]);
    Organisation::factory()->count(2)->create();

    $this->withToken($plain)->getJson('/api/v1/organizations?per_page=1')
        ->assertOk()
        ->assertHeader('Link', '<https://id.example.test/api/v1/organizations?per_page=1&page=1>; rel="first", '
            .'<https://id.example.test/api/v1/organizations?per_page=1&page=2>; rel="next", '
            .'<https://id.example.test/api/v1/organizations?per_page=1&page=2>; rel="last"');
    $this->withToken($plain)->getJson('/api/v1/applications')
        ->assertOk()
        ->assertHeader('Link', '<https://id.example.test/api/v1/applications?page=1>; rel="first", <https://id.example.test/api/v1/applications?page=1>; rel="last"');
});
