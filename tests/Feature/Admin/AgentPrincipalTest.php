<?php

declare(strict_types=1);

use App\Actions\AddOrganisationMemberAction;
use App\Actions\DeleteUserAction;
use App\Actions\RemoveOrganisationMemberAction;
use App\Enums\PrincipalTypeEnum;
use App\Models\Client;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Passport\Passport;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Spatie\Activitylog\Models\Activity;

/**
 * Agent and service principals (#317): created on Admin → Agents with their own
 * client_credentials client, short-lived tokens (RFC 6749 §4.4), checked at use time, and
 * suspended at once with every token, also when their owner is offboarded or erased.
 */
beforeEach(function (): void {
    config(['oidc.provider_issuer' => 'https://id.example.test']);
});

/**
 * @return array{admin: User, organisation: Organisation, owner: User}
 */
function agentFixture(): array
{
    $admin = instanceAdmin();
    $organisation = Organisation::factory()->create();
    $owner = User::factory()->create(['email' => 'owner@example.test']);
    app(AddOrganisationMemberAction::class)->execute($organisation, $owner, ['member']);

    return ['admin' => $admin, 'organisation' => $organisation, 'owner' => $owner];
}

/**
 * @param  array{admin: User, organisation: Organisation, owner: User}  $fixture
 * @return array{principal: Principal, client: Client, secret: string}
 */
function createAgentThroughAdmin(array $fixture, ?string $ownerEmail = 'owner@example.test', string $name = 'Report bot'): array
{
    test()->actingAs($fixture['admin'])
        ->post(route('admin.agents.store'), [
            'name' => $name,
            'type' => PrincipalTypeEnum::Agent->value,
            'organisation_id' => $fixture['organisation']->getKey(),
            'owner_email' => $ownerEmail,
        ])
        ->assertRedirect(route('admin.agents.index'))
        ->assertSessionHasNoErrors();

    /** @var array{client_id: string, client_secret: string} $credentials */
    $credentials = session('issued_agent_credentials');
    $client = Client::query()->findOrFail($credentials['client_id']);
    $principal = Principal::query()->findOrFail($client->principal_id);

    return ['principal' => $principal, 'client' => $client, 'secret' => $credentials['client_secret']];
}

function requestAgentToken(Client $client, string $secret): TestResponse
{
    return test()->post('/oauth/token', [
        'grant_type' => 'client_credentials',
        'client_id' => $client->getKey(),
        'client_secret' => $secret,
        'scope' => '',
    ]);
}

it('creates an owned agent with a client_credentials-only client and shows the secret once', function (): void {
    $fixture = agentFixture();
    $agent = createAgentThroughAdmin($fixture);
    $ownerPrincipal = Principal::query()->where('type', PrincipalTypeEnum::User->value)->where('user_id', $fixture['owner']->getKey())->sole();

    expect($agent['principal']->organisation_id)->toBe($fixture['organisation']->getKey())
        ->and($agent['principal']->owner_principal_id)->toBe($ownerPrincipal->getKey())
        ->and($agent['principal']->user_id)->toBeNull()
        ->and($agent['principal']->created_by)->toBe($fixture['admin']->getKey())
        ->and($agent['client']->principal_id)->toBe($agent['principal']->getKey())
        ->and($agent['client']->provider)->toBe('users')
        ->and($agent['client']->grant_types)->toBe(['client_credentials'])
        ->and($agent['client']->redirect_uris)->toBe([])
        ->and($agent['client']->secret)->not->toBe($agent['secret'])
        ->and(json_encode(DB::table('activity_log')->get(), JSON_THROW_ON_ERROR))->not->toContain($agent['secret']);

    expect(Activity::query()->where('log_name', 'agents')->where('event', 'created')->sole()->subject_id)
        ->toBe($agent['principal']->getKey());

    $this->actingAs($fixture['admin'])->get(route('admin.agents.index'))
        ->assertInertia(fn ($page) => $page->component('admin/agents/index')
            ->where('agents.0.name', 'Report bot')
            ->where('agents.0.is_active', true)
            ->where('issuedCredentials.client_secret', $agent['secret']));

    $this->actingAs($fixture['admin'])->get(route('admin.agents.index'))
        ->assertInertia(fn ($page) => $page->where('issuedCredentials', null));
});

it('pages agents and searches organisation choices beyond the first batch', function (): void {
    $admin = permissionAdmin();
    $organisation = createOrganisationWithOwner($admin, ['name' => 'Zebra operations']);
    $foreign = Organisation::factory()->create(['name' => 'Zebra outside']);
    foreach (range(1, 20) as $index) {
        createOrganisationWithOwner($admin, ['name' => "Division {$index}"]);
    }

    $principalIds = collect(range(1, 21))->map(function (int $index) use ($organisation): string {
        $id = (string) Str::uuid7();
        DB::table('principals')->insert([
            'id' => $id,
            'organisation_id' => $organisation->id,
            'type' => PrincipalTypeEnum::Agent->value,
            'name' => "Agent {$index}",
        ]);

        return $id;
    })->sortDesc()->values();

    $next = null;
    $this->actingAs($admin)->get(route('admin.agents.index'))
        ->assertInertia(function (AssertableInertia $page) use ($principalIds, &$next): void {
            $page->has('agents', 20)
                ->where('agents.0.id', $principalIds->first())
                ->where('pagination.total', 21)
                ->missing('organisations');
            $next = $page->toArray()['props']['pagination']['next'];
        });

    expect($next)->toBeString();
    $this->get($next)->assertInertia(fn (AssertableInertia $page) => $page
        ->has('agents', 1)
        ->where('agents.0.id', $principalIds->last()));

    $this->getJson(route('admin.agents.organisation-options'))
        ->assertOk()->assertJsonCount(20, 'data')->assertJsonPath('total', 21)
        ->assertJsonMissing(['id' => $organisation->id]);
    $this->getJson(route('admin.agents.organisation-options', ['search' => 'Zebra']))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $organisation->id)
        ->assertJsonMissing(['id' => $foreign->id]);
});

it('caps matching organisation and agent totals while leaving later pages available', function (): void {
    $admin = instanceAdmin();
    $organisations = collect(range(1, 1001))->map(fn (int $number): array => [
        'id' => (string) Str::uuid7(),
        'name' => "Fleet organisation {$number}",
        'slug' => "fleet-organisation-{$number}",
    ]);

    foreach ($organisations->chunk(100) as $batch) {
        DB::table('organisations')->insert($batch->all());
        DB::table('principals')->insert($batch->map(fn (array $organisation): array => [
            'id' => (string) Str::uuid7(),
            'organisation_id' => $organisation['id'],
            'type' => PrincipalTypeEnum::Agent->value,
            'name' => $organisation['name'].' agent',
        ])->all());
    }

    $this->actingAs($admin)->getJson(route('admin.agents.organisation-options', ['search' => 'Fleet organisation']))
        ->assertOk()->assertJsonCount(20, 'data')
        ->assertJsonPath('total', 1000)
        ->assertJsonPath('is_total_capped', true);
    $this->get(route('admin.agents.index'))->assertInertia(fn (AssertableInertia $page) => $page
        ->has('agents', 20)
        ->where('pagination.total', 1000)
        ->where('pagination.is_total_capped', true)
        ->where('pagination.next', fn (mixed $url): bool => is_string($url)));
});

it('gives the same agent owner error for an unknown email, a foreign member and an inactive member', function (): void {
    $actor = permissionAdmin();
    $organisation = createOrganisationWithOwner($actor);
    $outsider = User::factory()->create();
    createOrganisationWithOwner($outsider);
    $inactiveMember = User::factory()->create(['is_active' => false]);
    organisationMembershipFixture(['organisation_id' => $organisation->id, 'user_id' => $inactiveMember->id, 'roles' => ['member']]);

    foreach ([$outsider->email, 'unknown@example.test', $inactiveMember->email] as $email) {
        $this->actingAs($actor)->post(route('admin.agents.store'), [
            'name' => 'Stray bot',
            'type' => PrincipalTypeEnum::Agent->value,
            'organisation_id' => $organisation->id,
            'owner_email' => $email,
        ])->assertSessionHasErrors(['owner_email' => 'The owner must be an active member of the organisation.']);
    }

    expect(Principal::query()->where('type', PrincipalTypeEnum::Agent->value)->exists())->toBeFalse()
        ->and(Client::query()->whereNotNull('principal_id')->exists())->toBeFalse();
});

it('issues short-lived client_credentials tokens to an agent only', function (): void {
    $agent = createAgentThroughAdmin(agentFixture(), ownerEmail: null);

    $response = requestAgentToken($agent['client'], $agent['secret'])->assertOk();

    expect($response->json('expires_in'))->toBeLessThanOrEqual(900)
        ->and($response->json())->not->toHaveKey('refresh_token')
        ->and($response->json())->not->toHaveKey('id_token');

    // An application with client_credentials keeps the normal lifetime.
    $application = createOidcClient(isConfidential: true);
    $application->forceFill(['grant_types' => ['authorization_code', 'client_credentials']])->save();

    expect(requestAgentToken($application, (string) $application->plainSecret)->assertOk()->json('expires_in'))->toBeGreaterThan(900);
});

it('suspends an agent at once: client, tokens and new token requests', function (): void {
    $fixture = agentFixture();
    $agent = createAgentThroughAdmin($fixture);
    requestAgentToken($agent['client'], $agent['secret'])->assertOk();

    $this->actingAs($fixture['admin'])
        ->delete(route('admin.agents.destroy', $agent['principal']))
        ->assertRedirect(route('admin.agents.index'));

    expect($agent['principal']->fresh()?->deactivated_at)->not->toBeNull()
        ->and($agent['principal']->fresh()?->deactivation_reason)->toBe(DeactivationReasonEnum::Admin)
        ->and($agent['client']->fresh()?->revoked)->toBeTrue()
        ->and(Passport::token()->newQuery()->where('client_id', $agent['client']->getKey())->where('revoked', false)->exists())->toBeFalse()
        ->and(Activity::query()->where('log_name', 'agents')->where('event', 'suspended')->sole()->causer_id)->toEqual($fixture['admin']->getKey());

    requestAgentToken($agent['client'], $agent['secret'])->assertStatus(401)->assertJson(['error' => 'invalid_client']);
});

it('refuses a token for an expired agent at use time', function (): void {
    $agent = createAgentThroughAdmin(agentFixture(), ownerEmail: null);
    // Expiry fires no event: only the grant's use-time check stops it.
    $agent['principal']->forceFill(['expires_at' => now()->subMinute()])->save();

    requestAgentToken($agent['client'], $agent['secret'])->assertStatus(401)->assertJson(['error' => 'invalid_client']);
});

it('suspends an agent when its owner leaves the organisation', function (): void {
    $fixture = agentFixture();
    $agent = createAgentThroughAdmin($fixture);
    requestAgentToken($agent['client'], $agent['secret'])->assertOk();

    app(RemoveOrganisationMemberAction::class)->execute($fixture['organisation'], $fixture['owner']);

    expect($agent['principal']->fresh()?->deactivation_reason)->toBe(DeactivationReasonEnum::OwnerDeactivated)
        ->and($agent['client']->fresh()?->revoked)->toBeTrue()
        ->and(Passport::token()->newQuery()->where('client_id', $agent['client']->getKey())->where('revoked', false)->exists())->toBeFalse();

    requestAgentToken($agent['client'], $agent['secret'])->assertStatus(401);
});

it('suspends an agent when its owner is erased', function (): void {
    $fixture = agentFixture();
    $agent = createAgentThroughAdmin($fixture);
    requestAgentToken($agent['client'], $agent['secret'])->assertOk();

    app(DeleteUserAction::class)->execute($fixture['owner']);

    expect($agent['principal']->fresh()?->deactivated_at)->not->toBeNull()
        ->and($agent['client']->fresh()?->revoked)->toBeTrue()
        ->and(Passport::token()->newQuery()->where('client_id', $agent['client']->getKey())->where('revoked', false)->exists())->toBeFalse();

    requestAgentToken($agent['client'], $agent['secret'])->assertStatus(401);
});

it('keeps agent clients out of Applications', function (): void {
    $fixture = agentFixture();
    $agent = createAgentThroughAdmin($fixture);

    $this->actingAs($fixture['admin'])->get(route('admin.applications.index'))
        ->assertInertia(fn ($page) => $page->where('applications.data', fn ($applications): bool => collect($applications)->pluck('id')->doesntContain($agent['client']->getKey())));

    $this->actingAs($fixture['admin'])
        ->delete(route('admin.applications.destroy', $agent['client']))
        ->assertForbidden();
});

it('lets a reader list agents but not create or suspend them, and never suspends a member principal', function (): void {
    $fixture = agentFixture();
    $agent = createAgentThroughAdmin($fixture);
    $reader = permissionReader();

    $this->actingAs($reader)->get(route('admin.agents.index'))->assertOk();
    $this->actingAs($reader)->post(route('admin.agents.store'), [])->assertForbidden();
    $this->actingAs($reader)->delete(route('admin.agents.destroy', $agent['principal']))->assertForbidden();

    $memberPrincipal = Principal::query()->where('type', PrincipalTypeEnum::User->value)->firstOrFail();

    $this->actingAs($fixture['admin'])->delete(route('admin.agents.destroy', $memberPrincipal))->assertForbidden();

    expect($memberPrincipal->fresh()?->deactivated_at)->toBeNull();
});

it('reports a suspended agent token inactive on introspection', function (): void {
    $fixture = agentFixture();
    $agent = createAgentThroughAdmin($fixture);
    $accessToken = (string) requestAgentToken($agent['client'], $agent['secret'])->assertOk()->json('access_token');
    $introspect = fn (): TestResponse => $this->post('/oauth/introspect', [
        'token' => $accessToken,
        'client_id' => $agent['client']->getKey(),
        'client_secret' => $agent['secret'],
    ]);

    $introspect()->assertOk()->assertJson(['active' => true, 'client_id' => $agent['client']->getKey()]);

    $this->actingAs($fixture['admin'])->delete(route('admin.agents.destroy', $agent['principal']));

    // The revoked client can no longer even authenticate; the token row is revoked either way.
    expect($introspect()->json('active'))->not->toBeTrue()
        ->and(Passport::token()->newQuery()->where('client_id', $agent['client']->getKey())->sole()->revoked)->toBeTrue();
});

it('erases the names of the agents an erased owner had', function (): void {
    $fixture = agentFixture();
    $agent = createAgentThroughAdmin($fixture);
    $unownedAgent = createAgentThroughAdmin($fixture, ownerEmail: null, name: 'Shared bot');

    app(DeleteUserAction::class)->execute($fixture['owner']);

    // The access step renames the principal (laravel-access); the product step the client.
    expect($agent['principal']->fresh()?->name)->toBe('Erased owner')
        ->and($agent['client']->fresh()?->name)->toBe('[erased]')
        ->and($unownedAgent['principal']->fresh()?->name)->toBe('Shared bot')
        ->and($unownedAgent['client']->fresh()?->name)->toBe('Shared bot');
});

it('grants an agent token no Signaculum surface: neither the Admin API nor userinfo', function (): void {
    // The rule PrincipalCeiling would enforce has nothing to bound yet; a surface that starts
    // accepting agent tokens must call PrincipalCeiling::allows() against the owner first.
    $agent = createAgentThroughAdmin(agentFixture());
    $accessToken = (string) requestAgentToken($agent['client'], $agent['secret'])->assertOk()->json('access_token');

    $this->withToken($accessToken)->getJson(route('api.v1.users.index'))->assertUnauthorized();
    $this->withToken($accessToken)->getJson(route('oidc.userinfo'))->assertUnauthorized();
});
