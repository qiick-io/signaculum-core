<?php

declare(strict_types=1);

use App\Enums\ApiKeyScopeEnum;
use App\Models\User;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    $this->withoutVite();
    config(['app.debug' => false]);
    Route::middleware('web')->get('/__test/fault', fn () => throw new RuntimeException('secret detail'));
    Route::middleware('web')->post('/__test/expired', fn () => throw new TokenMismatchException);
});

test('an unexpected fault renders the shared error page without its message', function (): void {
    $this->actingAs(User::factory()->create())->get('/__test/fault')
        ->assertStatus(500)
        ->assertDontSee('secret detail')
        ->assertInertia(fn (AssertableInertia $page) => $page->component('errors/error-page')->where('status', 500));

    $this->getJson('/__test/fault')->assertStatus(500)->assertExactJson(['message' => 'Server Error']);
});

test('a fault while the page itself cannot be built still gives a plain 500', function (): void {
    $user = User::factory()->create();
    Route::middleware('web')->get('/__test/database-down', function (): never {
        DB::listen(fn () => throw new RuntimeException('database down'));

        throw new RuntimeException('secret detail');
    });

    $this->actingAs($user)->get('/__test/database-down')->assertStatus(500)->assertDontSee('secret detail');
});

test('an expired page goes back with a message', function (): void {
    $this->from('/login')->post('/__test/expired')
        ->assertStatus(303)
        ->assertRedirect('/login');
    $this->get('/login')->assertInertia(fn (AssertableInertia $page) => $page->hasFlash('toast.message', 'The page expired. Try again.'));

    $this->postJson('/__test/expired')->assertStatus(419);
});

test('a token request with malformed JSON gets an OAuth error', function (string $path): void {
    $this->call('POST', $path, server: ['CONTENT_TYPE' => 'application/json'], content: '{bad')
        ->assertStatus(400)
        ->assertHeaderContains('Cache-Control', 'no-store')
        ->assertJsonPath('error', 'invalid_request');
})->with(['/oauth/token', '/oauth/device/code']);

test('a missing record does not name its model', function (): void {
    ['plain' => $token] = adminApiKey([ApiKeyScopeEnum::UsersRead->value]);

    $this->withToken($token)->getJson('/api/v1/users/'.Str::uuid())
        ->assertNotFound()
        ->assertExactJson(['message' => 'Not found.', 'error' => 'not_found']);
});

test('the Admin API returns the stored time zone of a new user', function (): void {
    ['plain' => $token] = adminApiKey([ApiKeyScopeEnum::UsersWrite->value]);

    $this->withToken($token)->postJson('/api/v1/users', [
        'first_name' => 'New', 'email' => 'new@example.test', 'password' => 'willow copper orbit lantern',
    ])->assertCreated()->assertJsonPath('data.timezone', 'UTC');
});
