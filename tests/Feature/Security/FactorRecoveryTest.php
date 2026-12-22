<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Events\PasskeyRegistered;
use PragmaRX\Google2FA\Google2FA;

function signInWithRecoveryCode(User $account): void
{
    test()->post(route('login.store'), ['email' => $account->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'));
    test()->postJson(route('two-factor.login.store'), ['recovery_code' => 'recovery-code-1'])
        ->assertNoContent();
    test()->withCredentials()->withCookie(config('session.cookie'), session()->getId());
}

it('lets the sole super-admin recover TOTP once after signing in with a recovery code', function (): void {
    $account = User::factory()->instanceAdmin()->withTwoFactor()->create();
    signInWithRecoveryCode($account);

    $this->getJson(route('profile.export'))->assertStatus(423)->assertJsonMissingPath('canUseRecoveryCode');
    $this->deleteJson(route('two-factor.disable'))->assertOk();
    $this->deleteJson(route('two-factor.disable'))->assertStatus(423);
    expect($account->fresh()->hasEnabledTwoFactorAuthentication())->toBeFalse();

    $this->postJson(route('two-factor.enable'))->assertOk();
    $secret = $this->getJson(route('two-factor.secret-key'))->assertOk()->json('secretKey');
    $this->postJson(route('two-factor.confirm'), ['code' => app(Google2FA::class)->getCurrentOtp($secret)])
        ->assertOk();
    expect($account->fresh()->hasEnabledTwoFactorAuthentication())->toBeTrue();
    $this->postJson(route('two-factor.enable'))->assertStatus(423);
});

it('uses a saved code from the dialog for a single lost-passkey enrollment', function (bool $hasTotp): void {
    $account = $hasTotp ? User::factory()->withTwoFactor()->create() : User::factory()->create();
    $passkey = $account->passkeys()->create([
        'name' => 'Lost key',
        'credential_id' => 'lost-key',
        'credential' => ['transports' => ['usb']],
    ]);
    PasskeyRegistered::dispatch($account, $passkey);
    $code = $account->refresh()->recoveryCodes()[0];
    $this->actingAs($account)->withSession([Auth::guard('web')->getName() => $account->id]);
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    if (! $hasTotp) {
        $this->deleteJson(route('passkey.destroy', $passkey))->assertStatus(423)
            ->assertJsonMissingPath('canUseRecoveryCode');
    }

    $options = route('passkey.registration-options');
    $context = $this->getJson($options)->assertStatus(423)
        ->assertJsonPath('canUseRecoveryCode', true)->json('context');

    $proof = $this->postJson(route('access.step-up.recover-factor'), [
        'context' => $context,
        'code' => $code,
    ])->assertOk()->json('proof');
    $this->deleteJson(route('passkey.destroy', $passkey), headers: ['X-Step-Up-Proof' => $proof])
        ->assertStatus(423);
    $this->getJson($options, ['X-Step-Up-Proof' => $proof])->assertOk();
    $nextContext = $this->getJson($options, ['X-Step-Up-Proof' => $proof])
        ->assertStatus(423)->json('context');
    $this->postJson(route('access.step-up.recover-factor'), [
        'context' => $nextContext,
        'code' => $code,
    ])->assertUnprocessable();
    expect($account->fresh()->recoveryCodes())->not->toContain($code);
})->with(['passkey only' => false, 'passkey and TOTP' => true]);

it('honours fresh recovery sign-in when passkey setup checks before requesting options', function (): void {
    $account = User::factory()->withTwoFactor()->create();
    $account->passkeys()->create([
        'name' => 'Lost key',
        'credential_id' => 'lost-key',
        'credential' => ['transports' => ['usb']],
    ]);
    signInWithRecoveryCode($account);

    $options = route('passkey.registration-options');
    $this->getJson($options, ['X-Step-Up-Preflight' => '1'])->assertNoContent();
    $this->getJson($options)->assertOk();
    $this->getJson($options)->assertStatus(423);
});

it('expires sign-in recovery assurance after five minutes', function (): void {
    $account = User::factory()->withTwoFactor()->create();
    signInWithRecoveryCode($account);
    $this->travel(301)->seconds();

    $this->deleteJson(route('two-factor.disable'))->assertStatus(423);
    expect($account->fresh()->hasEnabledTwoFactorAuthentication())->toBeTrue();
});

it('rejects a second Fortify redemption even if the caller loaded an older code list', function (): void {
    $account = User::factory()->withTwoFactor()->create();
    $stale = $account->fresh();
    $code = $account->recoveryCodes()[0];

    $account->replaceRecoveryCode($code);
    $remainingCodes = $account->fresh()->recoveryCodes();

    expect(fn () => $stale->replaceRecoveryCode($code))->toThrow(ValidationException::class)
        ->and($account->fresh()->recoveryCodes())->toBe($remainingCodes)->not->toContain($code);
});
