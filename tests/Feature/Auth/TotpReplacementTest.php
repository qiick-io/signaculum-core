<?php

declare(strict_types=1);

use App\Enums\ActivityEventEnum;
use App\Models\User;
use App\Notifications\SecondFactorChangedNotification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;
use Laravel\Passport\Passport;
use LdapRecord\Container;
use LdapRecord\Testing\LdapFake;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Activitylog\Models\Activity;

/** A confirmed authenticator stays active until its replacement proves a code. */
beforeEach(function (): void {
    Notification::fake();
    $this->freezeSecond();
    $this->engine = new Google2FA;
    $this->oldSecret = $this->engine->generateSecretKey();
    $this->user = User::factory()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt($this->oldSecret),
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['saved-recovery-code'])),
        'two_factor_confirmed_at' => now()->subDay(),
    ]);
    $this->password = 'password';
    $this->step = intdiv(now()->getTimestamp(), $this->engine->getKeyRegeneration());
    $this->actingAs($this->user)->withSession([Auth::guard('web')->getName() => $this->user->id]);
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
});

/** Confirm with password and the old authenticator; each call uses its own TOTP step so no code is replayed. */
function passwordAndTotpProof(string $context, string $secret, int $step): ?string
{
    $attempt = test()->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password_and_totp'])
        ->assertOk()->json('attempt');

    return test()->postJson(route('access.step-up.verify'), [
        'attempt' => $attempt,
        'password' => test()->password,
        'code' => test()->engine->oathTotp($secret, $step),
    ])->json('proof');
}

function startTotpReplacement(): string
{
    $url = route('two-factor.enable');
    $context = test()->postJson($url, ['force' => true])->assertStatus(423)->json('context');
    $proof = passwordAndTotpProof($context, test()->oldSecret, test()->step - 1);
    test()->postJson($url, ['force' => true], ['X-Step-Up-Proof' => $proof])->assertOk();

    return test()->getJson(route('two-factor.secret-key'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->json('secretKey');
}

it('keeps the active authenticator until the replacement code is verified', function (): void {
    DB::table('sessions')->insert([
        ['id' => session()->getId(), 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => time()],
        ['id' => 'other-browser', 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => time()],
    ]);
    $previous = $this->user->refresh()->only(['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at']);
    $token = Passport::token()->forceFill([
        'id' => 'replacement-grant', 'user_id' => $this->user->id, 'client_id' => createOidcClient()->getKey(),
        'scopes' => [], 'revoked' => false, 'expires_at' => now()->addHour(),
    ]);
    $token->save();

    $newSecret = startTotpReplacement();
    $this->getJson(route('two-factor.qr-code'))->assertOk()->assertJsonStructure(['svg', 'url']);
    expect($newSecret)->not->toBe($this->oldSecret)
        ->and($this->user->refresh()->only(array_keys($previous)))->toEqual($previous);

    // The active app's code does not confirm the replacement.
    $this->postJson(route('two-factor.confirm'), ['code' => $this->engine->oathTotp($this->oldSecret, $this->step)])->assertUnprocessable();
    expect($this->user->refresh()->two_factor_secret)->toBe($previous['two_factor_secret']);
    $this->assertDatabaseHas('sessions', ['id' => 'other-browser']);
    expect($token->refresh()->revoked)->toBeFalse();
    Notification::assertNothingSent();

    $this->postJson(route('two-factor.confirm'), ['code' => $this->engine->oathTotp($newSecret, $this->step)])->assertOk();

    expect(Fortify::currentEncrypter()->decrypt($this->user->refresh()->two_factor_secret))->toBe($newSecret)
        ->and($this->user->two_factor_recovery_codes)->toBe($previous['two_factor_recovery_codes'])
        ->and($this->user->hasEnabledTwoFactorAuthentication())->toBeTrue();
    $this->assertDatabaseHas('sessions', ['id' => session()->getId()]);
    $this->assertDatabaseMissing('sessions', ['id' => 'other-browser']);
    expect($token->refresh()->revoked)->toBeTrue();
    expect(Activity::query()->where('event', ActivityEventEnum::TwoFactorReplaced->value)->where('subject_id', $this->user->id)->count())->toBe(1)
        ->and(Activity::query()->whereIn('event', [ActivityEventEnum::TwoFactorEnabled->value, ActivityEventEnum::TwoFactorConfirmed->value])->exists())->toBeFalse();
    Notification::assertSentToTimes($this->user, SecondFactorChangedNotification::class, 1);
    Notification::assertSentTo($this->user, SecondFactorChangedNotification::class,
        static fn (SecondFactorChangedNotification $notification): bool => $notification->secondFactorChange === ActivityEventEnum::TwoFactorReplaced);

    // The pending seed is forgotten, and the active seed is never served again.
    $this->getJson(route('two-factor.secret-key'))->assertForbidden();
});

it('claims the verified replacement code so it cannot be the TOTP half of a step-up', function (): void {
    $newSecret = startTotpReplacement();
    $this->postJson(route('two-factor.confirm'), ['code' => $this->engine->oathTotp($newSecret, $this->step)])->assertOk();

    $context = $this->putJson(route('user-password.update'))->assertStatus(423)->json('context');
    expect(passwordAndTotpProof($context, $newSecret, $this->step))->toBeNull()
        ->and(passwordAndTotpProof($context, $newSecret, $this->step + 1))->toBeString();
});

it('expires the pending replacement with its confirmation', function (): void {
    $newSecret = startTotpReplacement();
    $previous = $this->user->refresh()->two_factor_secret;

    $this->travel(301)->seconds();
    $this->getJson(route('two-factor.secret-key'))->assertStatus(423);
    $this->postJson(route('two-factor.confirm'), ['code' => $this->engine->getCurrentOtp($newSecret)])->assertStatus(423);
    expect($this->user->refresh()->two_factor_secret)->toBe($previous);
    Notification::assertNothingSent();
});

it('never replaces a confirmed authenticator in place through Fortify', function (): void {
    $previous = $this->user->refresh()->two_factor_secret;

    app(EnableTwoFactorAuthentication::class)($this->user, true);

    expect($this->user->refresh()->two_factor_secret)->toBe($previous);
    expect(Activity::query()->where('event', ActivityEventEnum::TwoFactorEnabled->value)->exists())->toBeFalse();
});

it('claims the first enrollment code so it cannot be the TOTP half of a step-up', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user)->withSession([Auth::guard('web')->getName() => $user->id]);
    $url = route('two-factor.enable');
    $context = $this->postJson($url)->assertStatus(423)->json('context');
    $attempt = $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password'])->assertOk()->json('attempt');
    $proof = $this->postJson(route('access.step-up.verify'), ['attempt' => $attempt, 'password' => 'password'])->assertOk()->json('proof');
    $this->postJson($url, [], ['X-Step-Up-Proof' => $proof])->assertOk();
    $secret = $this->getJson(route('two-factor.secret-key'))->assertOk()->json('secretKey');
    $this->postJson(route('two-factor.confirm'), ['code' => $this->engine->oathTotp($secret, $this->step)])->assertOk();

    $context = $this->putJson(route('user-password.update'))->assertStatus(423)->json('context');
    expect(passwordAndTotpProof($context, $secret, $this->step))->toBeNull()
        ->and(passwordAndTotpProof($context, $secret, $this->step + 1))->toBeString();
});

it('signs in only with the active authenticator, before and after the replacement', function (bool $isConfirmed): void {
    $newSecret = startTotpReplacement();
    if ($isConfirmed) {
        $this->postJson(route('two-factor.confirm'), ['code' => $this->engine->oathTotp($newSecret, $this->step)])->assertOk();
    }

    Auth::guard('web')->logout();
    $this->flushSession();
    $this->post(route('login.store'), ['email' => $this->user->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'));

    // Codes of the next step were used neither for confirmation nor for setup.
    $oldCode = $this->engine->oathTotp($this->oldSecret, $this->step + 1);
    $newCode = $this->engine->oathTotp($newSecret, $this->step + 1);
    $this->postJson(route('two-factor.login.store'), ['code' => $isConfirmed ? $oldCode : $newCode])->assertUnprocessable();
    $this->assertGuest();
    $this->postJson(route('two-factor.login.store'), ['code' => $isConfirmed ? $newCode : $oldCode])->assertNoContent();
    $this->assertAuthenticatedAs($this->user);
})->with(['pending' => false, 'confirmed' => true]);

it('replaces the authenticator of an LDAP-sourced account', function (): void {
    fakeLdapDirectory();
    enableLdapSettings();
    $this->user->forceFill([
        'password' => null,
        'ldap_guid' => (string) Str::uuid(),
        'ldap_dn' => 'cn=directory-user,dc=local,dc=com',
    ])->save();
    $this->password = 'test-directory-password';
    Container::getConnection('default')->getLdapConnection()->expect(
        LdapFake::operation('bind')->once()->with([$this->user->ldap_dn, $this->password])->andReturnResponse(),
    );
    DB::table('sessions')->insert([
        ['id' => session()->getId(), 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => time()],
        ['id' => 'other-browser', 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => time()],
    ]);
    $token = Passport::token()->forceFill([
        'id' => 'ldap-replacement-grant', 'user_id' => $this->user->id, 'client_id' => createOidcClient()->getKey(),
        'scopes' => [], 'revoked' => false, 'expires_at' => now()->addHour(),
    ]);
    $token->save();

    $newSecret = startTotpReplacement();
    expect($token->refresh()->revoked)->toBeFalse();
    $this->postJson(route('two-factor.confirm'), ['code' => $this->engine->oathTotp($newSecret, $this->step)])->assertOk();

    expect(Fortify::currentEncrypter()->decrypt($this->user->refresh()->two_factor_secret))->toBe($newSecret)
        ->and($token->refresh()->revoked)->toBeTrue();
    $this->assertDatabaseHas('sessions', ['id' => session()->getId()]);
    $this->assertDatabaseMissing('sessions', ['id' => 'other-browser']);
    expect(Activity::query()->where('event', ActivityEventEnum::TwoFactorReplaced->value)->where('subject_id', $this->user->id)->count())->toBe(1);
});
