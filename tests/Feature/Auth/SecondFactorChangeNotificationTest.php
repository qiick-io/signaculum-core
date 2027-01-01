<?php

declare(strict_types=1);

use App\Enums\ActivityEventEnum;
use App\Models\OidcSession;
use App\Models\Principal;
use App\Models\User;
use App\Notifications\SecondFactorChangedNotification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Passkey;
use Laravel\Passport\Passport;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Activitylog\Models\Activity;

/**
 * Factor changes mail the account owner and write an `auth` activity entry.
 */
beforeEach(function () {
    Notification::fake();

    Features::twoFactorAuthentication(['confirm' => true, 'confirmPassword' => true]);
    Features::passkeys(['confirmPassword' => true]);

    $this->user = User::factory()->create(['email' => 'owner@example.test']);
});

function storedPasskeyFor(User $user, string $name = 'Office key'): Passkey
{
    $passkey = new Passkey([
        'name' => $name,
        'credential_id' => 'credential-'.$name,
        'credential' => ['transports' => ['usb'], 'aaguid' => '00000000-0000-0000-0000-000000000000'],
    ]);
    $passkey->user_id = $user->getKey();
    $passkey->save();

    return $passkey;
}

function assertSecondFactorChangeRecorded(User $user, ActivityEventEnum $secondFactorChange, User|Principal|null $causer = null): Activity
{
    Notification::assertSentTo(
        $user,
        SecondFactorChangedNotification::class,
        fn (SecondFactorChangedNotification $notification): bool => $notification->secondFactorChange === $secondFactorChange,
    );

    $activity = Activity::query()->where('event', $secondFactorChange->value)->sole();

    expect($activity->log_name)->toBe('auth')
        ->and($activity->subject_type)->toBe($user->getMorphClass())
        ->and((string) $activity->subject_id)->toBe((string) $user->getKey())
        ->and((string) $activity->causer_id)->toBe((string) ($causer ?? $user)->getKey());

    return $activity;
}

test('enabling, confirming and disabling TOTP each mail the owner and log an event', function () {
    $this->actingAs($this->user);

    $this->post(route('two-factor.enable'))->assertRedirect();
    assertSecondFactorChangeRecorded($this->user, ActivityEventEnum::TwoFactorEnabled);

    $secret = decrypt($this->user->refresh()->two_factor_secret);
    $this->getJson(route('two-factor.secret-key'))->assertOk()->assertJsonPath('secretKey', $secret);
    $this->post(route('two-factor.confirm'), ['code' => app(Google2FA::class)->getCurrentOtp($secret)])->assertRedirect();
    assertSecondFactorChangeRecorded($this->user, ActivityEventEnum::TwoFactorConfirmed);
    $this->getJson(route('two-factor.secret-key'))->assertForbidden();

    $this->delete(route('two-factor.disable'))->assertRedirect();
    assertSecondFactorChangeRecorded($this->user, ActivityEventEnum::TwoFactorDisabled);

    Notification::assertSentToTimes($this->user, SecondFactorChangedNotification::class, 3);
});

test('regenerating recovery codes mails the owner and logs an event', function () {
    $user = User::factory()->withTwoFactor()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('two-factor.regenerate-recovery-codes'))
        ->assertRedirect();

    assertSecondFactorChangeRecorded($user, ActivityEventEnum::RecoveryCodesRegenerated);
});

test('registering a passkey mails the owner and logs its id and name', function () {
    $passkey = storedPasskeyFor($this->user, 'New laptop');

    $this->actingAs($this->user);
    PasskeyRegistered::dispatch($this->user, $passkey);

    $activity = assertSecondFactorChangeRecorded($this->user, ActivityEventEnum::PasskeyRegistered);

    expect($activity->properties->only(['passkey_id', 'passkey_name'])->all())->toBe([
        'passkey_id' => $passkey->getKey(),
        'passkey_name' => 'New laptop',
    ]);
    expect($this->user->refresh()->recoveryCodes())->toHaveCount(8);

    $codes = $this->user->recoveryCodes();
    $this->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))->assertOk();
    expect($this->user->refresh()->recoveryCodes())->toBe($codes);
    $this->getJson(route('two-factor.recovery-codes'))->assertOk()->assertExactJson($codes);
    $this->postJson(route('two-factor.enable'))->assertOk();
    $this->deleteJson(route('two-factor.disable'))->assertOk();
    expect($this->user->refresh()->recoveryCodes())->toBe($codes);
});

test('deleting a passkey mails the owner and logs an event', function () {
    $passkey = storedPasskeyFor($this->user);
    $token = Passport::token()->forceFill([
        'id' => 'passkey-owner-grant', 'user_id' => $this->user->id, 'client_id' => createOidcClient()->getKey(),
        'scopes' => [], 'revoked' => false, 'expires_at' => now()->addHour(),
    ]);
    $token->save();

    $this->actingAs($this->user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->delete(route('passkey.destroy', $passkey));

    expect(Passkey::query()->whereKey($passkey->getKey())->exists())->toBeFalse()
        ->and($token->refresh()->revoked)->toBeTrue();

    assertSecondFactorChangeRecorded($this->user, ActivityEventEnum::PasskeyDeleted);
});

test('an admin factor reset removes credentials and sessions and records the actor', function (bool $hasTotp) {
    $user = $hasTotp ? User::factory()->withTwoFactor()->create() : User::factory()->create();
    $passkey = storedPasskeyFor($user);
    PasskeyRegistered::dispatch($user, $passkey);
    $admin = instanceAdmin();
    $oidcSession = OidcSession::query()->create([
        'user_id' => $user->id,
        'laravel_session_id' => 'target-browser-session',
        'oidc_session_id' => (string) Str::uuid(),
    ]);
    DB::table(config('session.table'))->insert([
        'id' => 'target-browser-session',
        'user_id' => $user->id,
        'payload' => '',
        'last_activity' => now()->timestamp,
    ]);

    $this->actingAs($admin)->get(route('admin.users.index', ['search' => $user->email]))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('users.data.0.has_two_factor', true));

    $this->delete(route('admin.users.two-factor.destroy', $user))
        ->assertRedirect(route('admin.users.index'));

    if ($hasTotp) {
        assertSecondFactorChangeRecorded($user, ActivityEventEnum::TwoFactorDisabled, causer: $admin);
    }

    assertSecondFactorChangeRecorded($user, ActivityEventEnum::PasskeyDeleted, causer: $admin);
    $this->assertModelMissing($passkey);
    $this->assertDatabaseMissing(config('session.table'), ['id' => 'target-browser-session']);
    expect($oidcSession->refresh()->isOpen())->toBeFalse();
    expect($user->refresh()->recoveryCodes())->toBe([]);
    Notification::assertNotSentTo($admin, SecondFactorChangedNotification::class);
})->with(['passkey only' => false, 'passkey and TOTP' => true]);

test('an admin resetting their own factors is signed out of the current browser', function () {
    $admin = instanceAdmin();
    $passkey = storedPasskeyFor($admin);
    PasskeyRegistered::dispatch($admin, $passkey);

    $this->actingAs($admin)
        ->withSession(['reset-session-marker' => true])
        ->delete(route('admin.users.two-factor.destroy', $admin))
        ->assertRedirect(route('login'))
        ->assertSessionMissing(Auth::guard('web')->getName())
        ->assertSessionMissing('reset-session-marker');

    $this->assertGuest('web');
    $this->assertModelMissing($passkey);
    assertSecondFactorChangeRecorded($admin, ActivityEventEnum::PasskeyDeleted, causer: $admin);
});

test('an admin API two-factor reset names the key service account as the causer and the key creator', function () {
    $user = User::factory()->withTwoFactor()->create();
    $passkey = storedPasskeyFor($user);
    ['admin' => $admin, 'plain' => $plainApiKey, 'apiKey' => $apiKey] = adminApiKey();

    $this->withToken($plainApiKey)
        ->postJson('/api/v1/users/'.$user->subject.'/reset-two-factor')
        ->assertOk();

    $activity = assertSecondFactorChangeRecorded($user, ActivityEventEnum::TwoFactorDisabled, causer: $apiKey->ownerPrincipal);
    assertSecondFactorChangeRecorded($user, ActivityEventEnum::PasskeyDeleted, causer: $apiKey->ownerPrincipal);
    $this->assertModelMissing($passkey);

    expect($activity->properties?->get('api_key_created_by'))->toBe($admin->subject);
});

test('the alert mail names the change and the account in the owner locale', function (string $locale, string $expectedChange) {
    $this->user->forceFill(['locale' => $locale])->save();

    $mail = (new SecondFactorChangedNotification(ActivityEventEnum::PasskeyRegistered))->toMail($this->user);
    $renderedMail = (string) $mail->render();

    expect($mail->subject)->not->toBeEmpty()
        ->and($mail->introLines)->toContain($expectedChange)
        ->and($mail->actionUrl)->toBe(route('security.edit'))
        ->and($renderedMail)->toContain('owner@example.test');
})->with([
    'en' => ['en', 'A passkey was added.'],
    'it' => ['it', 'È stata aggiunta una passkey.'],
    'de' => ['de', 'Ein Passkey wurde hinzugefügt.'],
]);

test('every second-factor change has its mail line in each locale', function (string $locale) {
    foreach ([
        ActivityEventEnum::TwoFactorEnabled,
        ActivityEventEnum::TwoFactorConfirmed,
        ActivityEventEnum::TwoFactorDisabled,
        ActivityEventEnum::RecoveryCodesRegenerated,
        ActivityEventEnum::PasskeyRegistered,
        ActivityEventEnum::PasskeyDeleted,
    ] as $secondFactorChange) {
        $translationKey = 'second_factors.changes.'.$secondFactorChange->value;

        expect(__($translationKey, [], $locale))->not->toBe($translationKey);
    }
})->with(['en', 'it', 'de']);
