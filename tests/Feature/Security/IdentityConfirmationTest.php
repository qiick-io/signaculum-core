<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\StepUp\SignaculumStepUpService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;

/** Exercise the shared browser workflow through real, session-bound HTTP requests. */
it('requires recent identity for a personal export and expires it after five minutes', function (): void {
    $account = User::factory()->create();
    $this->actingAs($account)->withSession([Auth::guard('web')->getName() => $account->id]);
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    $context = $this->getJson(route('profile.export'))->assertStatus(423)->json('context');

    $attempt = $this->postJson(route('access.step-up.begin'), [
        'context' => $context,
        'method' => 'password',
    ])->assertOk()->json('attempt');
    $this->postJson(route('access.step-up.verify'), [
        'attempt' => $attempt,
        'password' => 'password',
    ])->assertOk()->assertJsonMissingPath('proof')->assertSessionMissing('auth.password_confirmed_at');

    $this->getJson(route('profile.export'))->assertOk();
    $this->travel(301)->seconds();
    $this->getJson(route('profile.export'))->assertStatus(423);
});

it('binds email-change confirmation to the submitted profile', function (): void {
    Notification::fake();
    $account = User::factory()->create();
    $this->actingAs($account)->withSession([Auth::guard('web')->getName() => $account->id]);
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    $profile = [
        'first_name' => $account->first_name,
        'last_name' => $account->last_name,
        'email' => 'updated@example.test',
        'locale' => 'en',
        'timezone' => 'UTC',
    ];
    $context = $this->patchJson(route('profile.update'), $profile)->assertStatus(423)->json('context');
    $attempt = $this->postJson(route('access.step-up.begin'), [
        'context' => $context,
        'method' => 'password',
    ])->assertOk()->json('attempt');
    $proof = $this->postJson(route('access.step-up.verify'), [
        'attempt' => $attempt,
        'password' => 'password',
    ])->assertOk()->json('proof');

    $this->patchJson(route('profile.update'), [...$profile, 'email' => 'different@example.test'], [
        'X-Step-Up-Proof' => $proof,
    ])->assertStatus(423);
    $this->patchJson(route('profile.update'), $profile, ['X-Step-Up-Proof' => $proof])
        ->assertRedirect(route('profile.edit'));

    expect($account->fresh()->email)->toBe($profile['email'])
        ->and($account->fresh()->email_verified_at)->toBeNull();
});

it('requires a recovered browser to restore a factor before confirming a sensitive action', function (): void {
    $account = User::factory()->create();
    $this->actingAs($account)->withSession([
        Auth::guard('web')->getName() => $account->id,
        SignaculumStepUpService::RECOVERED_SESSION => true,
    ]);
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    $context = $this->getJson(route('profile.export'))->assertStatus(423)->json('context');

    $this->postJson(route('access.step-up.begin'), ['context' => $context])->assertForbidden();
});
