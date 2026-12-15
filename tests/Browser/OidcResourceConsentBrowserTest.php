<?php

declare(strict_types=1);

use App\Models\User;

require_once __DIR__.'/BrowserSeedHelpers.php';

it('shows the exact resource before the user approves an application', function (string $mode) {
    $resource = 'https://resource.example.test/organisation';
    $client = createOidcClient(false);
    config([
        'oidc.resource_indicators' => [$resource],
        'oidc.client_resource_indicators' => [$client->getKey() => [$resource]],
    ]);
    $this->actingAs(User::factory()->create(['locale' => 'en']));

    visitA11y(authorizeUrl($client, pkcePair()['challenge'], ['resource' => $resource]), $mode)
        ->assertSee('This application requests access to')
        ->assertSee($resource)
        ->assertPresent('[data-test="approve-authorization"]')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
