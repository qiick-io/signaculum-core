<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Laravel\Passkeys\Events\PasskeyVerified;
use PragmaRX\Google2FA\Google2FA;
use Qiick\Access\Enums\StepUpMethodEnum;
use Tests\Support\StepUpFixture;

it('restores password confirmation only after a successful password sign-in', function (): void {
    $user = User::factory()->create();
    $stepUp = new StepUpFixture($user);
    $readLocks = fn (): array => [$stepUp->isLocked(StepUpMethodEnum::Password), $stepUp->isLocked(StepUpMethodEnum::Totp)];
    $stepUp->lock(StepUpMethodEnum::Password);
    $stepUp->lock(StepUpMethodEnum::Totp);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong-password']);
    $this->assertGuest();
    expect($readLocks())->toBe([true, true]);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect();
    $this->assertAuthenticatedAs($user);
    expect($readLocks())->toBe([false, true]);
});

it('restores TOTP confirmation after verifying a replacement authenticator', function (): void {
    $user = User::factory()->instanceAdmin()->withTwoFactor()->create();
    $stepUp = new StepUpFixture($user);
    $stepUp->lock(StepUpMethodEnum::Totp);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'));
    $this->postJson(route('two-factor.login.store'), ['recovery_code' => 'recovery-code-1'])->assertNoContent();
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());

    $this->deleteJson(route('two-factor.disable'))->assertOk();
    $this->postJson(route('two-factor.enable'))->assertOk();
    expect($stepUp->isLocked(StepUpMethodEnum::Totp))->toBeTrue();

    $secret = $this->getJson(route('two-factor.secret-key'))->assertOk()->json('secretKey');
    $this->postJson(route('two-factor.confirm'), ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertOk();

    expect($stepUp->isLocked(StepUpMethodEnum::Totp))->toBeFalse();
});

it('restores only the factors verified in a completed two-factor sign-in', function (bool $usesRecoveryCode): void {
    $secret = (new Google2FA)->generateSecretKey();
    $user = User::factory()->create([
        'two_factor_secret' => encrypt($secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['saved-recovery-code'])),
        'two_factor_confirmed_at' => now(),
    ]);
    $stepUp = new StepUpFixture($user);
    $readLocks = fn (): array => [
        $stepUp->isLocked(StepUpMethodEnum::Password),
        $stepUp->isLocked(StepUpMethodEnum::Totp),
        $stepUp->isLocked(StepUpMethodEnum::RecoveryCode),
    ];
    $stepUp->lock(StepUpMethodEnum::Password);
    $stepUp->lock(StepUpMethodEnum::Totp);
    $stepUp->lock(StepUpMethodEnum::RecoveryCode);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'));
    $this->assertGuest();
    expect($readLocks())->toBe(array_fill(0, 3, true));

    $this->postJson(route('two-factor.login.store'), ['code' => 'invalid'])->assertUnprocessable();
    $this->assertGuest();
    expect($readLocks())->toBe(array_fill(0, 3, true));

    $credential = $usesRecoveryCode ? ['recovery_code' => 'saved-recovery-code'] : ['code' => (new Google2FA)->getCurrentOtp($secret)];
    $this->postJson(route('two-factor.login.store'), $credential)->assertNoContent();
    $this->assertAuthenticatedAs($user);
    expect($readLocks())->toBe($usesRecoveryCode
        ? [false, true, false]
        : [false, false, true]);
})->with(['authenticator code' => false, 'saved recovery code' => true]);

it('restores just the verified passkey when sign-in completes', function (): void {
    $user = User::factory()->create();
    $passkey = $user->passkeys()->create([
        'name' => 'Laptop',
        'credential_id' => 'laptop-key',
        'credential' => ['transports' => ['internal']],
    ]);
    $stepUp = new StepUpFixture($user);
    $otherCredential = 'other-key';
    $readLocks = fn (): array => [
        $stepUp->isLocked(StepUpMethodEnum::Passkey, $passkey->credential_id),
        $stepUp->isLocked(StepUpMethodEnum::Passkey, $otherCredential),
    ];
    $stepUp->lock(StepUpMethodEnum::Passkey, $passkey->credential_id);
    $stepUp->lock(StepUpMethodEnum::Passkey, $otherCredential);
    request()->setRouteResolver(fn () => app('router')->getRoutes()->getByName('passkey.login'));
    request()->setLaravelSession(app('session.store'));

    PasskeyVerified::dispatch($user, $passkey);
    expect($readLocks())->toBe([true, true]);

    Auth::guard('web')->login($user);
    expect($readLocks())->toBe([false, true]);
});
