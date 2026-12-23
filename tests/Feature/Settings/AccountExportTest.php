<?php

declare(strict_types=1);

use App\Enums\OrganisationRoleEnum;
use App\Models\Organisation;
use App\Models\User;
use App\Services\AccountExportService;
use App\Services\SignInIdentifierService;
use Illuminate\Http\Request;
use Qiick\Audit\AuditContext;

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
    AuditContext::rememberHttpRequest(Request::create('/login', 'POST', server: ['REMOTE_ADDR' => '203.0.113.5']));
    foreach ([
        ['identifier_hash' => $currentKeyHash],
        ['identifier_hash' => $previousKeyHash],
        ['identifier' => 'Export@example.test'],
        ['identifier_hash' => $signInIdentifiers->hash('someone@example.test')],
        ['identifier_hash' => null],
    ] as $properties) {
        activity('auth')->causedByAnonymous()->event('failed')->withProperties($properties)->log('Failed login attempt');
    }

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

    expect(app(AccountExportService::class)->exportFor($user, 'session')['failed_sign_ins'])->toBe([]);
});

test('guests cannot export account data', function () {
    $this->get(route('profile.export'))->assertRedirect(route('login'));
});
