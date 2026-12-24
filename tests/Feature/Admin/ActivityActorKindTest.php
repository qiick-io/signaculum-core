<?php

declare(strict_types=1);

use App\Enums\ApiKeyScopeEnum;
use App\Models\User;
use Qiick\Audit\Models\Activity;

function latestActorKind(string $event): ?string
{
    return Activity::query()->where('event', $event)->latest('id')->firstOrFail()->properties['actor_kind'] ?? null;
}

it('records what a signed-in person does in the browser as a web session', function (): void {
    $user = User::factory()->create(['password' => 'a password long enough']);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'a password long enough']);
    expect(latestActorKind('login'))->toBe('web_session');

    $this->patch(route('profile.update'), [
        'first_name' => 'Renamed',
        'last_name' => $user->last_name,
        'email' => $user->email,
        'locale' => 'en',
        'timezone' => 'UTC',
    ])->assertSessionHasNoErrors();
    expect(latestActorKind('updated'))->toBe('web_session');

    $this->post(route('logout'));
    expect(latestActorKind('logout'))->toBe('web_session');
});

it('keeps unattended for a failed sign-in and for work outside a browser request', function (): void {
    $this->post(route('login.store'), ['email' => 'nobody@example.test', 'password' => 'wrong']);
    expect(latestActorKind('failed'))->toBe('unattended');

    User::factory()->create()->update(['first_name' => 'Synchronised']);
    expect(latestActorKind('updated'))->toBe('unattended');
});

it('keeps the credential kind for an Admin API key', function (): void {
    ['plain' => $token] = adminApiKey([ApiKeyScopeEnum::OrganisationsWrite->value]);

    $this->withToken($token)->postJson('/api/v1/organisations', ['name' => 'Through The Key', 'slug' => 'through-the-key'])->assertCreated();

    expect(Activity::query()->latest('id')->firstOrFail()->properties['actor_kind'])->toBe('api_key');
});
