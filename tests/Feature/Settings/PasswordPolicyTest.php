<?php

declare(strict_types=1);

use App\Actions\CreateUserAction;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\UpdateUserAction;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Qiick\Access\Enums\PasswordPolicyEnum;
use Spatie\Activitylog\Models\Activity;

/**
 * The shared qiick/laravel-access password policy (NIST SP 800-63B-4, #214): strong by default,
 * no composition rules, the local blocklist, an opt-in Have I Been Pwned check, Argon2id hashes
 * on every writer, and legacy bcrypt hashes moved to Argon2id at sign-in.
 */
const POLICY_PASSWORD = 'correct horse battery staple';

function passwordPolicyAdmin(): User
{
    return User::factory()->instanceAdmin()->create();
}

/** Confirmed password session required by RequirePassword on the security PUT. */
function asPasswordConfirmedAdmin(): mixed
{
    return test()->actingAs(passwordPolicyAdmin())
        ->withSession(['auth.password_confirmed_at' => time()]);
}

function isArgon2idHash(?string $hash): bool
{
    return $hash !== null && password_get_info($hash)['algoName'] === 'argon2id';
}

it('defaults to the strong policy with the breach check off', function () {
    $settings = app(SettingsRepositoryService::class);

    expect($settings->passwordPolicy())->toBe(PasswordPolicyEnum::Strong)
        ->and($settings->rejectsCompromisedPasswords())->toBeFalse();

    $passes = fn (string $password): bool => validator(['password' => $password], ['password' => Password::default()])->passes();

    expect($passes('fourteen chars'))->toBeFalse()
        ->and($passes('alllowercaseletters'))->toBeTrue()
        ->and($passes(str_repeat('a', 129)))->toBeFalse()
        ->and($passes(Hash::make(POLICY_PASSWORD)))->toBeFalse();
});

it('shows the policy and its guidance to instance admins', function () {
    asPasswordConfirmedAdmin()
        ->get(route('instance.security.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/authentication-security')
            ->where('instance.password_policy', 'strong')
            ->where('instance.breach_check', false)
            ->missing('instance.password_min_length')
            ->where('passwordGuidance', fn (string $guidance): bool => str_contains($guidance, '15'))
            ->where('passwordGuidance', fn (string $guidance): bool => str_contains($guidance, '128')));
});

it('shares the guidance and its policy minimum on the password reset page', function () {
    // @qiick/password-input reads both top-level props under every new-password field.
    $this->get(route('password.reset', ['token' => 'any-token']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('passwordGuidance', __('access::passwords.guidance', ['min' => 15, 'max' => 128]))
            ->where('passwordMinLength', 15));
});

it('saves the strong policy and the breach check', function () {
    asPasswordConfirmedAdmin()
        ->put(route('instance.security.update'), securitySettingsPayload(['breach_check' => '1']))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('instance.security.edit'));

    $settings = app(SettingsRepositoryService::class);

    expect($settings->passwordPolicy())->toBe(PasswordPolicyEnum::Strong)
        ->and($settings->rejectsCompromisedPasswords())->toBeTrue();
});

it('refuses a policy below strong, since a password can be the only factor', function (string $policy) {
    asPasswordConfirmedAdmin()
        ->put(route('instance.security.update'), securitySettingsPayload(['password_policy' => $policy]))
        ->assertSessionHasErrors('password_policy');

    expect(app(SettingsRepositoryService::class)->passwordPolicy())->toBe(PasswordPolicyEnum::Strong);
})->with(['medium', 'weak', 'custom']);

it('ignores the removed length and composition settings', function () {
    asPasswordConfirmedAdmin()
        ->put(route('instance.security.update'), securitySettingsPayload([
            'password_min_length' => 6,
            'password_require_symbols' => '1',
        ]))
        ->assertSessionHasNoErrors();

    $stored = DB::table('settings')->pluck('key')->all();

    expect($stored)->not->toContain('password_min_length')
        ->and($stored)->not->toContain('password_require_symbols');
});

it('checks Have I Been Pwned only when the opt-in is enabled', function () {
    $prefix = strtoupper(substr(sha1(POLICY_PASSWORD), 0, 5));
    $suffix = strtoupper(substr(sha1(POLICY_PASSWORD), 5));
    Http::fake(["api.pwnedpasswords.com/range/{$prefix}" => Http::response("{$suffix}:99\n", 200)]);

    expect(validator(['password' => POLICY_PASSWORD], ['password' => Password::default()])->passes())->toBeTrue();
    Http::assertNothingSent();

    app(SettingsRepositoryService::class)->save(['breach_check' => true]);

    expect(validator(['password' => POLICY_PASSWORD], ['password' => Password::default()])->fails())->toBeTrue();
});

it('applies the policy and stores Argon2id when an admin creates or edits a user', function () {
    $this->actingAs(passwordPolicyAdmin())
        ->post(route('admin.users.store'), [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada@example.com',
            'password' => 'GoodPass1!xx',
        ])
        ->assertSessionHasErrors('password');

    $this->actingAs(passwordPolicyAdmin())
        ->post(route('admin.users.store'), [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada@example.com',
            'password' => POLICY_PASSWORD,
        ])
        ->assertRedirect();

    $user = User::query()->where('email', 'ada@example.com')->sole();

    expect(isArgon2idHash($user->password))->toBeTrue()
        ->and(Hash::check(POLICY_PASSWORD, $user->password))->toBeTrue();
});

it('validates and hashes in the user actions themselves, whatever the caller', function () {
    expect(fn () => app(CreateUserAction::class)->execute('Ada', null, 'ada@example.com', 'short'))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(CreateUserAction::class)->execute('Ada', null, 'ada@example.com', Hash::make(POLICY_PASSWORD)))
        ->toThrow(ValidationException::class);

    $user = User::factory()->create();

    expect(fn () => app(UpdateUserAction::class)->execute($user, 'Ada', null, $user->email, 'short'))
        ->toThrow(ValidationException::class);

    app(UpdateUserAction::class)->execute($user, 'Ada', null, $user->email, POLICY_PASSWORD);

    expect(isArgon2idHash($user->refresh()->password))->toBeTrue();
});

it('applies the policy when a user changes their password', function () {
    $user = User::factory()->create(['password' => Hash::make('password')]);

    $this->withIdentityConfirmationFixture()->actingAs($user)
        ->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'LongEnough1a',
            'password_confirmation' => 'LongEnough1a',
        ])
        ->assertSessionHasErrors('password');

    $this->withIdentityConfirmationFixture()->actingAs($user)
        ->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => POLICY_PASSWORD,
            'password_confirmation' => POLICY_PASSWORD,
        ])
        ->assertSessionHasNoErrors();

    expect(isArgon2idHash($user->refresh()->password))->toBeTrue()
        ->and(Hash::check(POLICY_PASSWORD, $user->password))->toBeTrue();
});

it('moves a legacy bcrypt hash to Argon2id at password sign-in', function () {
    $user = User::factory()->create();
    // A row written before Argon2id: bypass the cast, which refuses another algorithm.
    DB::table('users')->where('id', $user->id)->update(['password' => password_hash('legacy password', PASSWORD_BCRYPT)]);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'legacy password']);

    $this->assertAuthenticatedAs($user);
    expect(isArgon2idHash($user->refresh()->password))->toBeTrue()
        ->and(Hash::check('legacy password', $user->password))->toBeTrue();
});

it('refuses a legacy bcrypt match for a password of 72 bytes or more', function () {
    $longPassword = str_repeat('a', 80);
    $user = User::factory()->create();
    DB::table('users')->where('id', $user->id)->update(['password' => password_hash($longPassword, PASSWORD_BCRYPT)]);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => $longPassword]);

    $this->assertGuest();
    expect(password_get_info((string) $user->refresh()->password)['algoName'])->toBe('bcrypt');
});

it('requires a recent password confirmation before saving authentication security settings', function () {
    $this->actingAs(passwordPolicyAdmin())
        ->put(route('instance.security.update'), securitySettingsPayload(['breach_check' => '1']))
        ->assertRedirect(route('password.confirm'));

    expect(app(SettingsRepositoryService::class)->rejectsCompromisedPasswords())->toBeFalse();
});

it('requires a recent password confirmation before opening authentication security settings', function () {
    $this->actingAs(passwordPolicyAdmin())
        ->get(route('instance.security.edit'))
        ->assertRedirect(route('password.confirm'));
});

it('stops a legacy sign-in whose rehash would overwrite a password reset committed meanwhile', function () {
    $user = User::factory()->create();
    DB::table('users')->where('id', $user->id)->update(['password' => password_hash('legacy password', PASSWORD_BCRYPT)]);
    $resetHash = Hash::make('the reset passphrase');
    // The reset commits right after the sign-in read the account, so the hash it verifies is stale.
    $isReset = false;
    User::retrieved(function (User $retrieved) use ($user, $resetHash, &$isReset): void {
        if (! $isReset && $retrieved->is($user)) {
            $isReset = true;
            DB::table('users')->where('id', $user->id)->update(['password' => $resetHash]);
        }
    });

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'legacy password'])
        ->assertSessionHasErrors();

    $this->assertGuest();
    expect(DB::table('users')->where('id', $user->id)->value('password'))->toBe($resetHash);
});

it('records the breach check state in the settings audit', function () {
    foreach (['1', '0'] as $value) {
        asPasswordConfirmedAdmin()
            ->put(route('instance.security.update'), securitySettingsPayload(['breach_check' => $value]))
            ->assertSessionHasNoErrors();
    }

    $changes = Activity::query()->where('log_name', 'settings')->where('properties->setting->key', 'breach_check')
        ->orderBy('id')->get();

    expect($changes)->toHaveCount(2)
        ->and($changes[0]->attribute_changes['attributes']['breach_check'])->toBeTrue()
        ->and($changes[1]->attribute_changes['old']['breach_check'])->toBeTrue()
        ->and($changes[1]->attribute_changes['attributes']['breach_check'])->toBeFalse();
});

it('refuses the product words and the current Application Name, and accepts a passphrase that only contains one', function () {
    $isAllowed = fn (string $password): bool => validator(['password' => $password], ['password' => Password::defaults()])->passes();

    expect($isAllowed('SiGnAcUlUm-2026-2027'))->toBeFalse()
        ->and($isAllowed('QIICK-2026-2027-!!'))->toBeFalse()
        ->and($isAllowed('Signaculum2026!harbour'))->toBeTrue()
        ->and($isAllowed('harbour_lights_2026'))->toBeTrue();

    app(SettingsRepositoryService::class)->save(['app_name' => 'Harbour Lights']);

    expect($isAllowed('harbour_lights_2026'))->toBeFalse();
});

it('checks the new account\'s words when an admin creates a user, never the admin\'s', function () {
    $admin = User::factory()->instanceAdmin()->create(['first_name' => 'Margaret', 'last_name' => 'Hamilton']);
    $payload = ['first_name' => 'Grace', 'last_name' => 'Hopper', 'email' => 'grace@example.com'];

    $this->actingAs($admin)->post(route('admin.users.store'), [...$payload, 'password' => 'Grace-Hopper-1906!'])
        ->assertSessionHasErrors(['password' => __('access::passwords.context_specific')]);
    $this->actingAs($admin)->post(route('admin.users.store'), [...$payload, 'password' => 'Margaret-Hamilton-1936'])
        ->assertSessionHasNoErrors();
});

it('checks the password owner in writers outside a form request', function (Closure $write) {
    expect(fn () => DB::transaction(fn () => $write('Harbourmaster-2026!')))
        ->toThrow(ValidationException::class, __('access::passwords.context_specific'));
})->with([
    'a reset, for the account the broker resolved' => [fn (string $password) => app(ResetUserPassword::class)
        ->reset(User::factory()->create(['first_name' => 'Harbourmaster']), ['password' => $password, 'password_confirmation' => $password])],
    'user creation' => [fn (string $password) => app(CreateUserAction::class)->execute('Harbourmaster', null, 'grace@example.com', $password)],
    'an edit, with the new name' => [fn (string $password) => app(UpdateUserAction::class)
        ->execute($user = User::factory()->create(), 'Harbourmaster', null, $user->email, $password)],
]);
