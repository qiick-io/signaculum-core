<?php

declare(strict_types=1);

use App\Enums\ApiKeyScopeEnum;
use App\Models\Client;
use App\Models\Organisation;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Database\Eloquent\Model;

beforeEach(fn () => $this->withIdentityConfirmationFixture());

/** Write the same row just before the model's own insert, as a second request that won the race. */
function insertFirst(string $model, Closure $row): void
{
    $hasInserted = false;
    $model::creating(function (Model $record) use (&$hasInserted, $row): void {
        if (! $hasInserted) {
            $hasInserted = true;
            $row();
        }
    });
}

it('answers a lost race for a unique value with the validation error of the field', function (): void {
    $this->actingAs(instanceAdmin());

    insertFirst(Organisation::class, fn () => Organisation::factory()->create(['slug' => 'raced']));
    $this->post(route('organisations.store'), ['name' => 'Raced', 'slug' => 'raced'])->assertSessionHasErrors('slug');

    insertFirst(User::class, fn () => User::factory()->create(['email' => 'raced@example.test']));
    $this->post(route('admin.users.store'), [
        'first_name' => 'Raced', 'email' => 'raced@example.test', 'password' => 'willow copper orbit lantern',
    ])->assertSessionHasErrors('email');

    insertFirst(UserGroup::class, fn () => UserGroup::factory()->create(['name' => 'Raced group']));
    $this->postJson(route('admin.groups.store'), ['name' => 'Raced group'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');
});

it('keeps another duplicate key a server error', function (): void {
    $this->actingAs(instanceAdmin());
    $subject = User::factory()->create()->subject;
    User::creating(fn (User $user) => $user->forceFill(['subject' => $subject]));

    $this->post(route('admin.users.store'), [
        'first_name' => 'New', 'email' => 'new@example.test', 'password' => 'willow copper orbit lantern',
    ])->assertServerError();
});

it('refuses a list of redirect URIs that does not fit in its column', function (string $field): void {
    $uris = array_map(static fn (int $number): string => "https://rp{$number}.example.test/callback", range(1, 3000));
    $valid = ['https://client.example.test/callback'];
    $payload = [
        'name' => 'Too many',
        'is_confidential' => true,
        'is_first_party' => false,
        'is_client_credentials_enabled' => false,
        'is_device_authorization_enabled' => false,
        'is_pushed_authorization_required' => false,
    ];

    $this->actingAs(instanceAdmin())->post(route('admin.applications.store'), [
        ...$payload, 'redirect_uris' => implode("\n", $valid), $field => implode("\n", $uris),
    ])->assertSessionHasErrors($field);

    ['plain' => $token] = adminApiKey([ApiKeyScopeEnum::ApplicationsWrite->value]);
    auth()->forgetGuards();
    $this->withToken($token)->postJson('/api/v1/applications', [...$payload, 'redirect_uris' => $valid, $field => $uris])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect(Client::query()->where('name', 'Too many')->exists())->toBeFalse();
})->with(['redirect_uris', 'post_logout_redirect_uris']);

it('removes the controls that reverse a name and leaves secrets alone', function (): void {
    $override = "\u{202E}";
    $password = "willow{$override} copper orbit lantern";

    $this->actingAs(instanceAdmin())->post(route('admin.users.store'), [
        'first_name' => "Mia{$override}", 'last_name' => "\u{2066}מרים\u{2069}", 'email' => 'MIA@Example.test', 'password' => $password,
    ])->assertSessionHasNoErrors();

    $user = User::query()->where('email', 'mia@example.test')->sole();
    expect($user->name)->toBe('Mia מרים')
        ->and(password_verify($password, (string) $user->password))->toBeTrue();
});

it('sends a person who opens the notifications address to the dashboard', function (): void {
    $this->actingAs(User::factory()->create());

    $this->get(route('notifications.index'))->assertRedirect(route('dashboard'));
    $this->getJson(route('notifications.index'))->assertOk()->assertJsonPath('total', 0);
});
