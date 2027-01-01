<?php

declare(strict_types=1);

use App\Actions\CreateFirstOwnerAction;
use App\Data\FirstOwnerData;
use App\Data\OrganisationData;
use App\Enums\OrganisationRoleEnum;
use App\Models\Organisation;
use App\Models\User;
use App\Services\SetupTokenService;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rules\Password;
use Inertia\Testing\AssertableInertia;
use Qiick\Settings\Contracts\SettingsContract;

beforeEach(function (): void {
    Password::defaults(fn (): Password => Password::min(12)->mixedCase()->numbers());
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
});

it('prints a fragment-only link and renders setup without disclosing the token', function (): void {
    config(['app.url' => 'https://identity.example.test/']);

    expect(Artisan::call('signaculum:setup-link'))->toBe(0);
    $matched = preg_match('~^https://identity\.example\.test/setup#token=([A-Za-z0-9]{48})$~m', Artisan::output(), $link);
    expect($matched)->toBe(1);
    $token = $link[1];

    $row = DB::table('settings')->where('group', 'setup')->sole();
    $state = json_decode(app(SettingsContract::class)
        ->secret('first_owner')->reveal(), true, flags: JSON_THROW_ON_ERROR);
    expect($row->value)->not->toContain($token)
        ->and($row->encryption)->toStartWith('v3:')
        ->and($state['hash'])->toBe(hash('sha256', $token))
        ->and($state['alg'])->toBe('sha256')
        ->and($state['schema_version'])->toBe(1);

    $this->get(route('setup.show'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/setup')->missing('setupToken'))
        ->assertDontSee($token);
    $this->postJson(route('setup.validate', ['setup_token' => $token]))->assertForbidden();
    $this->postJson(route('setup.validate'), ['setup_token' => $token])->assertNoContent();
    $this->assertDatabaseCount('users', 0);
});

it('rejects unusable setup tokens at both verification and submission', function (string $tokenState): void {
    $this->freezeTime();
    $tokens = app(SetupTokenService::class);
    $token = $tokens->issue();

    match ($tokenState) {
        'expired' => $this->travel(1)->hour(),
        'replaced' => $tokens->issue(),
        'wrong' => $token = str_repeat('z', 48),
        'missing' => $token = null,
    };

    $payload = ['setup_token' => $token];
    $this->postJson(route('setup.validate'), $payload)->assertForbidden();
    $this->postJson(route('setup.store'), $payload)->assertForbidden();
    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('organisations', 0);
})->with(['expired', 'replaced', 'wrong', 'missing']);

it('rejects token checks and claims without CSRF protection', function (): void {
    app()->detectEnvironment(fn (): string => 'local');
    $payload = ['setup_token' => app(SetupTokenService::class)->issue()];

    $this->postJson(route('setup.validate'), $payload)->assertStatus(419);
    $this->postJson(route('setup.store'), $payload)->assertStatus(419);
});

it('shares a rate limit between link checks and setup submissions', function (): void {
    for ($attempt = 0; $attempt < 10; $attempt++) {
        $this->postJson(route('setup.validate'))->assertForbidden();
    }

    $this->postJson(route('setup.store'))->assertTooManyRequests();
});

it('protects the valid link from guesses sharing its client address', function (): void {
    $token = app(SetupTokenService::class)->issue();

    for ($attempt = 0; $attempt < 10; $attempt++) {
        $this->postJson(route('setup.validate'), ['setup_token' => Str::random(48)])->assertForbidden();
    }

    $this->postJson(route('setup.store'), ['setup_token' => Str::random(48)])->assertTooManyRequests();
    $this->postJson(route('setup.validate', ['setup_token' => $token]))->assertTooManyRequests();
    $this->postJson(route('setup.validate'), ['setup_token' => $token])->assertNoContent();
});

it('shares a setup attempt bucket only for the same client behind a trusted proxy', function (): void {
    TrustProxies::at(['10.0.0.0/24']);
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.10']);

    for ($attempt = 0; $attempt < 10; $attempt++) {
        $this->postJson(route('setup.validate'), [], ['X-Forwarded-For' => '192.0.2.10'])->assertForbidden();
    }

    // The proxy appends the real client address, so changing an earlier hop cannot reset the limit.
    $this->postJson(route('setup.store'), [], ['X-Forwarded-For' => '192.0.2.11, 192.0.2.10'])
        ->assertTooManyRequests();
    $this->postJson(route('setup.validate'), [], ['X-Forwarded-For' => '192.0.2.11'])
        ->assertForbidden();
});

it('locks setup for an existing account including a soft-deleted account', function (bool $isDeleted): void {
    $token = app(SetupTokenService::class)->issue();
    User::factory()->create(['deleted_at' => $isDeleted ? now() : null]);

    $this->get(route('setup.show'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/setup-closed'));
    $this->postJson(route('setup.validate'), ['setup_token' => $token])->assertForbidden();
    $this->postJson(route('setup.store'), ['setup_token' => $token])->assertForbidden();
    $this->artisan('signaculum:setup-link')->assertFailed();
})->with([false, true]);

it('checks the instance password policy and keeps the token out of flashed input', function (): void {
    $token = app(SetupTokenService::class)->issue();

    $this->from(route('setup.show'))
        ->post(route('setup.store'), [
            'setup_token' => $token,
            'organisation_name' => 'First Studio',
            'first_name' => 'Ada',
            'email' => 'owner@example.test',
            'password' => 'weak',
            'password_confirmation' => 'weak',
        ])
        ->assertRedirect(route('setup.show'))
        ->assertSessionHasErrors('password')
        ->assertSessionMissingInput('setup_token');

    $this->postJson(route('setup.validate'), ['setup_token' => $token])->assertNoContent();
});

it('creates and signs in the first owner then permanently consumes the link', function (array $organisationInput, string $expectedName, string $expectedSlug): void {
    Notification::fake();
    config(['app.name' => 'Signaculum']);
    syncPermissions();
    $token = app(SetupTokenService::class)->issue();
    $payload = [
        'setup_token' => $token,
        ...$organisationInput,
        'first_name' => 'Ada',
        'last_name' => 'Owner',
        'email' => 'OWNER@example.test',
        'password' => 'A-random-Password42!',
        'password_confirmation' => 'A-random-Password42!',
    ];

    $this->post(route('setup.store'), $payload)->assertRedirect(route('dashboard'));

    $owner = User::query()->sole();
    $organisation = Organisation::query()->sole();
    $this->assertAuthenticatedAs($owner);
    expect($owner->email)->toBe('owner@example.test')
        ->and($owner->hasVerifiedEmail())->toBeFalse()
        ->and(Hash::check($payload['password'], $owner->password))->toBeTrue()
        ->and($owner->isSuperAdmin())->toBeTrue()
        ->and($organisation->name)->toBe($expectedName)
        ->and($organisation->slug)->toBe($expectedSlug)
        ->and($owner->principals()->sole()->organisation_id)->toBe($organisation->id)
        ->and($owner->organisationMemberships()->sole()->roles)->toBe([OrganisationRoleEnum::Owner->value])
        ->and(app(SetupTokenService::class)->isClosed())->toBeTrue();
    Notification::assertSentToTimes($owner, VerifyEmail::class, 1);
    $this->get(route('dashboard'))->assertRedirect(route('verification.notice'));

    $this->assertDatabaseCount('api_keys', 0);
    $this->postJson(route('setup.validate'), ['setup_token' => $token])->assertForbidden();
    $this->get(route('setup.show'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/setup-closed'));
    $this->postJson(route('setup.store'), $payload)->assertForbidden();
    $this->artisan('signaculum:setup-link')->assertFailed();
    $this->assertDatabaseCount('users', 1);
})->with([
    'custom name' => [['organisation_name' => 'First Studio'], 'First Studio', 'first-studio'],
    'prefilled name' => [['organisation_name' => 'Signaculum'], 'Signaculum', 'signaculum-organisation'],
    'blank name' => [['organisation_name' => ''], 'Signaculum', 'signaculum-organisation'],
    'whitespace name' => [['organisation_name' => '   '], 'Signaculum', 'signaculum-organisation'],
    'omitted name' => [[], 'Signaculum', 'signaculum-organisation'],
]);

it('rolls back the first owner and preserves the link when provisioning fails', function (): void {
    syncPermissions();
    $tokens = app(SetupTokenService::class);
    $token = $tokens->issue();
    $owner = new FirstOwnerData(new OrganisationData('First Studio', 'first-studio'), 'Ada', null, 'ada@example.test', 'A-random-Password42!');
    Event::listen('eloquent.creating: '.Organisation::class, function (): never {
        throw new RuntimeException('Organisation creation failed');
    });

    expect(fn () => app(CreateFirstOwnerAction::class)->execute($owner, $token))
        ->toThrow(RuntimeException::class, 'Organisation creation failed');

    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('organisations', 0);
    expect($tokens->isValid($token))->toBeTrue();
});

it('excludes a second connection while a claim is provisioning the owner', function (): void {
    $databaseFile = tempnam(sys_get_temp_dir(), 'signaculum-setup-');
    expect($databaseFile)->toBeString();
    $originalConnection = DB::getDefaultConnection();
    $connectionSettings = array_replace(config('database.connections.sqlite'), [
        'url' => null,
        'database' => $databaseFile,
        'busy_timeout' => 0,
    ]);
    config(['database.connections.setup_first' => $connectionSettings, 'database.connections.setup_second' => $connectionSettings]);

    try {
        DB::setDefaultConnection('setup_first');
        $this->artisan('migrate', ['--database' => 'setup_first', '--force' => true])->assertSuccessful();
        syncPermissions();
        $tokens = app(SetupTokenService::class);
        $token = $tokens->issue();
        $action = app(CreateFirstOwnerAction::class);
        $firstOwner = new FirstOwnerData(new OrganisationData('First Studio', 'first-studio'), 'Ada', null, 'ada@example.test', 'A-random-Password42!');
        $secondOwner = new FirstOwnerData(new OrganisationData('Second Studio', 'second-studio'), 'Chris', null, 'chris@example.test', 'A-random-Password43!');

        Event::listen('eloquent.creating: '.User::class, function () use ($tokens, $action, $secondOwner, $token): void {
            DB::setDefaultConnection('setup_second');

            try {
                expect($tokens->isValid($token))->toBeTrue();
                expect(fn () => $action->execute($secondOwner, $token))->toThrow(PDOException::class, 'database is locked');
            } finally {
                DB::setDefaultConnection('setup_first');
            }
        });

        expect($action->execute($firstOwner, $token)?->email)->toBe('ada@example.test');
        DB::setDefaultConnection('setup_second');
        expect($action->execute($secondOwner, $token))->toBeNull()
            ->and(User::query()->sole()->email)->toBe('ada@example.test')
            ->and(Organisation::query()->sole()->slug)->toBe('first-studio');
    } finally {
        DB::setDefaultConnection($originalConnection);
        DB::purge('setup_first');
        DB::purge('setup_second');
        unlink($databaseFile);
    }
});
