<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Passport\Passport;

/**
 * Application secret show-once / regenerate, typed delete, and strict redirect URIs (#26).
 */
function applicationAdmin(array $attributes = []): User
{
    return User::factory()->instanceAdmin()->create($attributes);
}

test('creating a confidential application flashes the plain secret once', function () {
    $admin = applicationAdmin();

    $this->actingAs($admin)
        ->post(route('admin.applications.store'), [
            'name' => 'Secret App',
            'redirect_uris' => 'https://app.example.test/callback',
            'is_confidential' => true,
            'is_first_party' => false,
            'is_client_credentials_enabled' => false,
            'is_device_authorization_enabled' => false,
            'is_pushed_authorization_required' => false,
        ])
        ->assertRedirect(route('admin.applications.index'));

    $this->actingAs($admin)
        ->get(route('admin.applications.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('plainTextSecret', fn ($secret): bool => is_string($secret) && $secret !== '')
            ->has('applications.data.0.discovery_url')
            ->has('applications.data.0.configure_command'));

    $this->actingAs($admin)
        ->get(route('admin.applications.index'))
        ->assertInertia(fn (Assert $page) => $page->where('plainTextSecret', null));
});

test('an instance admin regenerates a confidential client secret', function () {
    $admin = applicationAdmin();
    $client = createOidcClient();
    $previousSecret = $client->secret;

    $this->actingAs($admin)
        ->put(route('admin.applications.secret.update', $client))
        ->assertRedirect(route('admin.applications.index'));

    $client->refresh();

    expect($client->secret)->not->toBe($previousSecret)
        ->and($client->confidential())->toBeTrue();

    $this->actingAs($admin)
        ->get(route('admin.applications.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('plainTextSecret', fn ($secret): bool => is_string($secret) && $secret !== ''));
});

test('regenerating a public client secret is refused', function () {
    $admin = applicationAdmin();
    $client = createOidcClient(isConfidential: false);

    $this->actingAs($admin)
        ->put(route('admin.applications.secret.update', $client))
        ->assertForbidden();
});

test('an instance admin deletes an application with a typed name confirmation', function () {
    $admin = applicationAdmin();
    $client = createOidcClient();

    $this->actingAs($admin)
        ->delete(route('admin.applications.destroy', $client), [
            'confirmation' => 'wrong-name',
        ])
        ->assertSessionHasErrors('confirmation');

    $this->actingAs($admin)
        ->delete(route('admin.applications.destroy', $client), [
            'confirmation' => $client->name,
        ])
        ->assertRedirect(route('admin.applications.index'));

    expect(Client::query()->whereKey($client->getKey())->value('revoked'))->toBeTrue();

    $this->actingAs($admin)
        ->get(route('admin.applications.index'))
        ->assertInertia(fn (Assert $page) => $page->has('applications.data', 0));
});

test('application deletion revokes its grants with one update per token table', function () {
    $admin = applicationAdmin();
    $client = createOidcClient();
    $otherClient = createOidcClient();

    foreach ([$client, $client, $otherClient] as $position => $tokenClient) {
        $tokenId = str_pad((string) $position, 80, '0', STR_PAD_LEFT);
        $tokenClient->tokens()->create(['id' => $tokenId, 'revoked' => $position === 0]);
        Passport::refreshToken()->forceFill(['id' => $tokenId, 'access_token_id' => $tokenId, 'revoked' => false])->save();
    }

    $this->actingAs($admin);
    DB::enableQueryLog();

    try {
        $this->delete(route('admin.applications.destroy', $client), ['confirmation' => $client->name])
            ->assertRedirect(route('admin.applications.index'));

        $tokenUpdates = collect(DB::getQueryLog())->filter(
            fn (array $statement): bool => str_starts_with($statement['query'], 'update')
                && preg_match('/\boauth_(access|refresh)_tokens\b/', $statement['query']) === 1,
        );
        expect($tokenUpdates)->toHaveCount(2);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($client->tokens()->where('revoked', false)->count())->toBe(0)
        ->and($otherClient->tokens()->sole()->revoked)->toBeFalse()
        ->and(Passport::refreshToken()->newQuery()->where('revoked', false)->sole()->getKey())
        ->toBe($otherClient->tokens()->sole()->getKey());
});

test('a non admin cannot regenerate or delete applications', function () {
    $user = User::factory()->create();
    $client = createOidcClient();

    $this->actingAs($user)->put(route('admin.applications.secret.update', $client))->assertForbidden();
    $this->actingAs($user)->delete(route('admin.applications.destroy', $client), [
        'confirmation' => $client->name,
    ])->assertForbidden();
});

test('redirect uris must use HTTPS except HTTP loopback and must not contain fragments', function () {
    $admin = applicationAdmin();

    $this->actingAs($admin)
        ->post(route('admin.applications.store'), [
            'name' => 'Bad URIs',
            'redirect_uris' => "http://evil.example.test/callback\nhttps://ok.example.test/cb#fragment",
            'is_confidential' => true,
            'is_first_party' => false,
            'is_client_credentials_enabled' => false,
            'is_device_authorization_enabled' => false,
            'is_pushed_authorization_required' => false,
        ])
        ->assertSessionHasErrors('redirect_uris');

    $this->actingAs($admin)
        ->post(route('admin.applications.store'), [
            'name' => 'Localhost OK',
            'redirect_uris' => "http://localhost:3000/callback\nhttp://127.0.0.1/callback\nhttp://[::1]/callback\nhttps://app.example.test/cb",
            'is_confidential' => true,
            'is_first_party' => false,
            'is_client_credentials_enabled' => false,
            'is_device_authorization_enabled' => false,
            'is_pushed_authorization_required' => false,
        ])
        ->assertRedirect(route('admin.applications.index'));
});

// Credentials in a URI are sent in clear wherever it is logged, and `https://good.test@evil.test/`
// reads as one host while pointing at another, so a redirect URI never carries userinfo.
test('redirect uris must not contain a user name or password', function (string $redirectUri) {
    $admin = applicationAdmin();

    $this->actingAs($admin)
        ->post(route('admin.applications.store'), [
            'name' => 'Userinfo URIs',
            'redirect_uris' => $redirectUri,
            'is_confidential' => true,
            'is_first_party' => false,
            'is_client_credentials_enabled' => false,
            'is_device_authorization_enabled' => false,
            'is_pushed_authorization_required' => false,
        ])
        ->assertSessionHasErrors(['redirect_uris' => 'Redirect URIs must not contain a user name or password.']);
})->with([
    'user and password' => 'https://user:pass@app.example.test/cb',
    'user only' => 'https://app.example.test@evil.example.test/cb',
]);
