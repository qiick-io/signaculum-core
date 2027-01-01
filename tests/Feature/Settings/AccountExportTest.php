<?php

declare(strict_types=1);

use App\Enums\OrganisationRoleEnum;
use App\Models\Organisation;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\SignInIdentifierService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('a signed-in user downloads a JSON account export without secrets', function () {
    $user = User::factory()->create([
        'email' => 'export@example.test',
        'first_name' => 'Export',
        'last_name' => 'User',
    ]);

    $organisation = Organisation::factory()->create([
        'name' => 'Export Org',
        'slug' => 'export-org',
    ]);

    organisationMembershipFixture([
        'organisation_id' => $organisation->getKey(),
        'user_id' => $user->getKey(),
        'roles' => [OrganisationRoleEnum::Owner->value],
    ]);

    $response = $this->actingAs($user)->get(route('profile.export'));

    $response->assertOk();
    $response->assertHeader('content-type', 'application/json');

    $payload = $response->streamedContent();
    $decoded = json_decode($payload, true);

    expect($decoded)->toBeArray()
        ->and($decoded['profile']['email'])->toBe('export@example.test')
        ->and($decoded['profile']['first_name'])->toBe('Export')
        ->and($decoded['organisations'])->toHaveCount(1)
        ->and($decoded['organisations'][0]['slug'])->toBe('export-org')
        ->and($decoded)->not->toHaveKey('password')
        ->and(json_encode($decoded))->not->toContain('two_factor');
});

test('the export covers the personal data that the privacy page lists, without its secrets', function () {
    ['admin' => $user, 'apiKey' => $apiKey, 'plain' => $plainKey] = adminApiKey();
    $user->forceFill([
        'username' => 'export.person',
        'timezone' => 'Europe/Rome',
        'last_login_at' => now()->subDay(),
        'last_login_ip' => '203.0.113.7',
    ])->save();
    $apiKey->forceFill(['last_used_ip' => '203.0.113.8'])->save();
    $user->passkeys()->forceCreate(['name' => 'Work laptop', 'credential_id' => 'credential-id', 'credential' => ['publicKey' => 'credential-material']]);
    $group = UserGroup::factory()->create(['name' => 'Operators']);
    accessFixtureWrite($group, fn () => $group->users()->attach($user));
    $user->notifications()->create(['id' => (string) Str::uuid(), 'type' => 'notice', 'data' => ['title' => 'Key expires soon']]);

    $payload = $this->actingAs($user)->get(route('profile.export'))->assertOk()->streamedContent();
    $export = json_decode($payload, true);

    expect($export['profile'])->toMatchArray([
        'username' => 'export.person',
        'timezone' => 'Europe/Rome',
        'last_login_at' => $user->last_login_at->toIso8601String(),
        'last_login_ip' => '203.0.113.7',
    ])
        ->and($export['passkeys'])->toHaveCount(1)
        ->and($export['passkeys'][0]['name'])->toBe('Work laptop')
        ->and($export['api_keys'])->toHaveCount(1)
        ->and($export['api_keys'][0])->toMatchArray(['id' => $apiKey->public_id, 'last_used_ip' => '203.0.113.8'])
        ->and(array_column($export['access']['user_group_user']['rows'], 'group_name'))->toContain('Operators')
        ->and($export['notifications'][0]['data'])->toBe(['title' => 'Key expires soon'])
        ->and($payload)->not->toContain($plainKey)
        ->not->toContain($apiKey->key_hash)
        ->not->toContain('credential-material')
        ->not->toContain('credential-id');
});

test('the export leaves out what belongs to another person', function () {
    ['admin' => $other] = adminApiKey();
    $other->notifications()->create(['id' => (string) Str::uuid(), 'type' => 'notice', 'data' => ['title' => 'Not yours']]);

    $export = json_decode($this->actingAs(User::factory()->create())->get(route('profile.export'))->assertOk()->streamedContent(), true);

    expect($export['api_keys'])->toBe([])
        ->and($export['notifications'])->toBe([])
        ->and($export['passkeys'])->toBe([]);
});

test('streams all notification pages without reading them before download', function () {
    $user = User::factory()->create();

    foreach (range(1, 101) as $number) {
        $user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'notice',
            'data' => ['number' => $number],
            'created_at' => now()->addSeconds($number),
        ]);
    }

    DB::enableQueryLog();
    $download = $this->actingAs($user)->get(route('profile.export'))->assertOk();
    $notificationReads = fn (): array => array_values(array_filter(DB::getQueryLog(), fn (array $statement): bool => str_contains($statement['query'], '"notifications"')
        || str_contains($statement['query'], '`notifications`')));
    $readsBeforeDownload = count($notificationReads());
    $export = json_decode($download->streamedContent(), true, flags: JSON_THROW_ON_ERROR);
    $downloadReads = array_slice($notificationReads(), $readsBeforeDownload);
    DB::disableQueryLog();

    expect(array_column(array_column($export['notifications'], 'data'), 'number'))->toBe(range(101, 1))
        ->and($downloadReads)->toHaveCount(2)
        ->and($downloadReads[0]['query'])->toContain('limit 101');
});

test('the export lists failed sign-ins with the email, without the request behind them', function () {
    $user = User::factory()->create(['email' => 'export@example.test']);
    $signInIdentifiers = app(SignInIdentifierService::class);
    $currentKey = config('app.key');
    $previousKey = 'base64:'.base64_encode(str_repeat('p', 32));
    config(['app.key' => $previousKey]);
    $previousKeyHash = $signInIdentifiers->hash('export@example.test');
    config(['app.key' => $currentKey, 'app.previous_keys' => [$previousKey]]);
    $currentKeyHash = $signInIdentifiers->hash('export@example.test');

    $this->travel(1)->minutes();
    $this->freezeSecond();
    recordAuditHttpRequest($this, ['REMOTE_ADDR' => '203.0.113.5'], function () use ($currentKeyHash, $previousKeyHash, $signInIdentifiers): void {
        foreach ([
            ['identifier_hash' => $currentKeyHash],
            ['identifier_hash' => $previousKeyHash],
            ['identifier' => 'Export@example.test'],
            ['identifier_hash' => $signInIdentifiers->hash('someone@example.test')],
            ['identifier_hash' => null],
        ] as $properties) {
            activity('auth')->causedByAnonymous()->event('failed')->withProperties($properties)->log('Failed login attempt');
        }
    });

    $payload = $this->actingAs($user)->get(route('profile.export'))->assertOk()->streamedContent();

    expect(json_decode($payload, true)['failed_sign_ins'])->toBe(array_fill(0, 3, now()->toIso8601String()))
        ->and($payload)->not->toContain($currentKeyHash)
        ->and($payload)->not->toContain($previousKeyHash)
        ->and($payload)->not->toContain('203.0.113.5');
});

test('the export leaves out failed sign-ins from before the account got and confirmed its email', function (bool $isNewAccount) {
    $this->freezeSecond();
    $identifierHash = app(SignInIdentifierService::class)->hash('reused@example.test');
    $failedSignIn = fn () => activity('auth')->causedByAnonymous()->event('failed')->withProperties(['identifier_hash' => $identifierHash])->log('Failed login attempt');
    $user = User::factory()->create(['email' => 'first@example.test']);

    // Attempts on the previous owner of the address, the last one in the second it changes hands.
    $this->travel(1)->minutes();
    $failedSignIn();
    $this->travel(1)->minutes();
    $failedSignIn();

    if ($isNewAccount) {
        $user = User::factory()->create(['email' => 'reused@example.test']);
    } else {
        $user->update(['email' => 'reused@example.test']);
    }

    $failedSignInTimes = fn (): array => json_decode($this->actingAs($user)->get(route('profile.export'))->assertOk()->streamedContent(), true)['failed_sign_ins'];
    expect($failedSignInTimes())->toBe([]);

    $this->travel(1)->minutes();
    $failedSignIn();
    expect($failedSignInTimes())->toBe([now()->toIso8601String()]);
})->with(['a new account' => true, 'an account that changed its email' => false]);

test('the export lists no failed sign-ins for an email that is not confirmed', function () {
    $user = User::factory()->create(['email' => 'unconfirmed@example.test']);
    $user->forceFill(['email_verified_at' => null])->save();
    $this->travel(1)->minutes();
    activity('auth')->causedByAnonymous()->event('failed')
        ->withProperties(['identifier_hash' => app(SignInIdentifierService::class)->hash('unconfirmed@example.test')])->log('Failed login attempt');

    $export = json_decode($this->actingAs($user)->get(route('profile.export'))->assertOk()->streamedContent(), true);

    expect($export['failed_sign_ins'])->toBe([]);
});

test('guests cannot export account data', function () {
    $this->get(route('profile.export'))->assertRedirect(route('login'));
});
