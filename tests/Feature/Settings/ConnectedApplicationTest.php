<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->client = createOidcClient();
    $this->pkce = pkcePair();
});

/**
 * Sign the user in to the test client once, through the real authorization code flow.
 */
function connectApplication(object $testCase): void
{
    $testCase->actingAs($testCase->user);
    $code = approveAuthorization($testCase->client, $testCase->pkce['challenge'])['code'];
    redeemCode($testCase->client, $code, $testCase->pkce['verifier'])->assertOk();
}

test('connected apps lists the applications with live tokens', function () {
    connectApplication($this);

    $this->get(route('connected-applications.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('settings/connected-apps')
            ->has('applications', 1)
            ->where('applications.0.clientId', $this->client->getKey())
            ->where('applications.0.name', 'Example app')
            ->where('applications.0.scopes', ['email', 'openid', 'profile']));
});

test('an application with only expired and revoked tokens is not listed', function () {
    connectApplication($this);

    DB::table('oauth_access_tokens')->update(['expires_at' => now()->subDay()]);
    DB::table('oauth_refresh_tokens')->update(['revoked' => true]);

    $this->get(route('connected-applications.index'))
        ->assertInertia(fn ($page) => $page->has('applications', 0));
});

test('pages distinct clients and includes scopes from every token batch', function () {
    $clients = collect(range(1, 21))->map(fn () => createOidcClient())->sortBy('id')->values();
    $tokenAttributes = [
        'user_id' => $this->user->getKey(),
        'scopes' => '["openid"]',
        'revoked' => false,
        'created_at' => now()->startOfSecond(),
        'expires_at' => now()->addHour(),
    ];

    foreach ($clients as $client) {
        DB::table('oauth_access_tokens')->insert($tokenAttributes + ['id' => Str::random(80), 'client_id' => $client->id]);
    }

    foreach (range(1, 201) as $index) {
        DB::table('oauth_access_tokens')->insert([
            ...$tokenAttributes,
            'id' => str_pad((string) $index, 80, '0', STR_PAD_LEFT),
            'client_id' => $clients->first()->id,
            'scopes' => $index === 201 ? '["profile"]' : '["openid"]',
        ]);
    }

    $next = null;
    $this->actingAs($this->user)->get(route('connected-applications.index'))
        ->assertInertia(function (AssertableInertia $page) use ($clients, &$next): void {
            $page->has('applications', 20)
                ->where('applications.0.clientId', $clients->first()->id)
                ->where('applications.0.scopes', ['openid', 'profile'])
                ->where('pagination.total', 21);
            $next = $page->toArray()['props']['pagination']['next'];
        });

    expect($next)->toBeString();
    $this->get($next)->assertInertia(fn (AssertableInertia $page) => $page
        ->has('applications', 1)
        ->where('applications.0.clientId', $clients->last()->id)
        ->where('pagination.next', null));

    $this->get(route('dashboard'))->assertInertia(fn (AssertableInertia $page) => $page
        ->has('connectedApplications', 5)
        ->where('connectedApplicationCount', 21));
});

test('removing access revokes the tokens and brings the consent screen back', function () {
    connectApplication($this);

    $this->delete(route('connected-applications.destroy', $this->client->getKey()))
        ->assertRedirect(route('connected-applications.index'));

    expect(DB::table('oauth_access_tokens')->where('revoked', false)->exists())->toBeFalse()
        ->and(DB::table('oauth_refresh_tokens')->where('revoked', false)->exists())->toBeFalse();

    $this->get(authorizeUrl($this->client, pkcePair()['challenge']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('oauth/authorize'));
});

test('removing access leaves other users untouched', function () {
    connectApplication($this);
    $otherUser = User::factory()->create();

    $this->actingAs($otherUser)
        ->delete(route('connected-applications.destroy', $this->client->getKey()))
        ->assertRedirect();

    expect(DB::table('oauth_access_tokens')->where('user_id', $this->user->getKey())->where('revoked', false)->exists())->toBeTrue();
});

test('removing access with a non-uuid client id answers 404', function () {
    $this->actingAs($this->user)
        ->delete(route('connected-applications.destroy', 'not-a-uuid'))
        ->assertNotFound();
});
