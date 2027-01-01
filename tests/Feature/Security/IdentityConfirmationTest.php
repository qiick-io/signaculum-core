<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\SettingsRepositoryService;
use App\Services\StepUp\SignaculumStepUpService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Laravel\Passkeys\Passkey;
use LdapRecord\Container;
use LdapRecord\Testing\LdapFake;
use ParagonIE\ConstantTime\Base64UrlSafe;

/** Exercise the shared browser workflow through real, session-bound HTTP requests. */
it('binds export confirmation to one route and its filters and consumes it once', function (): void {
    $account = instanceAdmin();
    $this->actingAs($account)->withSession([Auth::guard('web')->getName() => $account->id]);
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    $this->get(route('profile.export'), ['Accept' => 'text/html'])
        ->assertOk()
        ->assertHeaderMissing('Content-Disposition')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/confirm-sensitive-action')
            ->where('challenge.code', 'identity_confirmation_required')
            ->has('challenge.context'));
    $context = $this->getJson(route('profile.export'))->assertStatus(423)->json('context');
    $session = session();
    $session->save();
    $session->replace([]);
    $session->start();
    expect($session->get(Auth::guard('web')->getName()))->toBe($account->id);

    $attempt = $this->postJson(route('access.step-up.begin'), [
        'context' => $context,
        'method' => 'password',
    ])->assertOk()->json('attempt');
    $proof = $this->postJson(route('access.step-up.verify'), [
        'attempt' => $attempt,
        'password' => 'password',
    ])->assertOk()->assertSessionMissing('auth.password_confirmed_at')->json('proof');

    $headers = ['X-Step-Up-Proof' => $proof];
    $activityUrl = route('admin.activity-logs.export', ['format' => 'json', 'search' => 'reviewed']);
    $differentFilters = route('admin.activity-logs.export', ['format' => 'json', 'search' => 'different']);
    $this->getJson(route('profile.export'))->assertStatus(423);
    $this->getJson($activityUrl, $headers)->assertStatus(423);
    $this->getJson(route('profile.export'), $headers)->assertOk();
    $this->getJson(route('profile.export'), $headers)->assertStatus(423);

    $context = $this->getJson($activityUrl)->assertStatus(423)->json('context');
    $attempt = $this->postJson(route('access.step-up.begin'), [
        'context' => $context,
        'method' => 'password',
    ])->assertOk()->json('attempt');
    $proof = $this->postJson(route('access.step-up.verify'), [
        'attempt' => $attempt,
        'password' => 'password',
    ])->assertOk()->json('proof');

    $this->getJson($differentFilters, ['X-Step-Up-Proof' => $proof])->assertStatus(423);
    $this->getJson($activityUrl, ['X-Step-Up-Proof' => $proof])->assertOk();
});

it('expires unused export confirmation after five minutes', function (): void {
    $account = User::factory()->create();
    $this->actingAs($account)->withSession([Auth::guard('web')->getName() => $account->id]);
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    $context = $this->getJson(route('profile.export'))->assertStatus(423)->json('context');
    $attempt = $this->postJson(route('access.step-up.begin'), [
        'context' => $context,
        'method' => 'password',
    ])->assertOk()->json('attempt');
    $proof = $this->postJson(route('access.step-up.verify'), [
        'attempt' => $attempt,
        'password' => 'password',
    ])->assertOk()->json('proof');

    $this->travel(5)->minutes();
    $this->getJson(route('profile.export'), ['X-Step-Up-Proof' => $proof])->assertStatus(423);
});

it('requires a strong method for passkey owners managing factors', function (): void {
    $account = User::factory()->create();
    $passkey = $account->passkeys()->create([
        'name' => 'Office key',
        'credential_id' => Base64UrlSafe::encodeUnpadded('office-credential'),
        'credential' => ['transports' => ['usb']],
    ]);
    expect($passkey)->toBeInstanceOf(Passkey::class);
    $this->actingAs($account)->withSession([
        Auth::guard('web')->getName() => $account->id,
        'auth.password_confirmed_at' => now()->getTimestamp(),
    ]);
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    $context = $this->deleteJson(route('passkey.destroy', $passkey))->assertStatus(423)->json('context');

    $this->postJson(route('access.step-up.begin'), ['context' => $context])
        ->assertOk()->assertJsonPath('methods', ['passkey']);
    $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'passkey'])
        ->assertOk()
        ->assertJsonPath('public_key.userVerification', 'required')
        ->assertJsonCount(1, 'public_key.allowCredentials')
        ->assertJsonPath('public_key.allowCredentials.0.id', $passkey->credential_id);
    $this->assertModelExists($passkey);
    $this->getJson(route('passkey.registration-options'))->assertStatus(423);
    $this->postJson(route('passkey.store'))->assertForbidden();
    $this->postJson(route('two-factor.enable'))->assertStatus(423);
});

it('requires a strong method before a passkey owner changes the password', function (): void {
    $account = User::factory()->create();
    $account->passkeys()->create([
        'name' => 'Office key',
        'credential_id' => Base64UrlSafe::encodeUnpadded('office-credential'),
        'credential' => ['transports' => ['usb']],
    ]);
    $this->actingAs($account)->withSession([Auth::guard('web')->getName() => $account->id]);
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    $passwordHash = $account->password;

    $context = $this->putJson(route('user-password.update'), [
        'current_password' => 'password',
        'password' => 'a-new-Passphrase-42!',
        'password_confirmation' => 'a-new-Passphrase-42!',
    ])->assertStatus(423)->json('context');

    $this->postJson(route('access.step-up.begin'), ['context' => $context])
        ->assertOk()->assertJsonPath('methods', ['passkey']);
    expect($account->fresh()->password)->toBe($passwordHash);
});

it('permits confirmed first-factor enrollment when the instance requires MFA', function (): void {
    app(SettingsRepositoryService::class)->save(['two_factor_required' => true]);
    $account = User::factory()->create();
    $this->actingAs($account)->withSession([Auth::guard('web')->getName() => $account->id]);
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    $options = route('passkey.registration-options');
    $context = $this->getJson($options)->assertStatus(423)->json('context');
    $attempt = $this->postJson(route('access.step-up.begin'), [
        'context' => $context,
        'method' => 'password',
    ])->assertOk()->json('attempt');
    $proof = $this->postJson(route('access.step-up.verify'), [
        'attempt' => $attempt,
        'password' => 'password',
    ])->assertOk()->json('proof');

    $this->getJson($options, ['X-Step-Up-Proof' => $proof])->assertOk();
    $this->postJson(route('passkey.store'))->assertUnprocessable();
    $this->postJson(route('passkey.store'))->assertForbidden();
    expect($account->passkeys()->exists())->toBeFalse();
});

it('confirms an LDAP account through a fresh directory bind', function (): void {
    fakeLdapDirectory();
    enableLdapSettings();
    $account = User::factory()->create([
        'password' => null,
        'ldap_guid' => (string) Str::uuid(),
        'ldap_dn' => 'cn=directory-user,dc=local,dc=com',
    ]);
    Container::getConnection('default')->getLdapConnection()->expect(
        LdapFake::operation('bind')->once()->with([$account->ldap_dn, 'test-directory-password'])->andReturnResponse(),
    );
    $this->actingAs($account)->withSession([Auth::guard('web')->getName() => $account->id]);
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    $context = $this->getJson(route('profile.export'))->assertStatus(423)->json('context');
    $attempt = $this->postJson(route('access.step-up.begin'), [
        'context' => $context,
        'method' => 'password',
    ])->assertOk()->json('attempt');

    $proof = $this->postJson(route('access.step-up.verify'), [
        'attempt' => $attempt,
        'password' => 'test-directory-password',
    ])->assertOk()->json('proof');
    $this->getJson(route('profile.export'), ['X-Step-Up-Proof' => $proof])->assertOk();
});

it('requires identity confirmation for sensitive administrator configuration', function (): void {
    $account = instanceAdmin();
    $this->actingAs($account);
    $client = createOidcClient();
    $webhook = existingWebhook();
    $group = UserGroup::factory()->create(['is_instance' => true]);
    $roleId = Role::findByName(RoleEnum::SuperAdmin->value, 'web')->id;

    $this->putJson(route('admin.applications.update', $client), [
        'redirect_uris' => 'https://client.example.test/new-callback',
    ])->assertStatus(423)->assertJsonPath('purpose', 'admin.applications.update');
    $this->putJson(route('instance.webhooks.update', $webhook), [
        'url' => 'https://hooks.example.test/next',
    ])->assertStatus(423)->assertJsonPath('purpose', 'instance.webhooks.update');
    $this->putJson(route('admin.groups.update', $group), [
        'role_ids' => [$roleId],
    ])->assertStatus(423)->assertJsonPath('purpose', 'admin.groups.update');
    $this->postJson(route('admin.groups.store'), [
        'role_ids' => [$roleId],
    ])->assertStatus(423)->assertJsonPath('purpose', 'admin.groups.store');

    $this->delete(route('admin.groups.destroy', $group))->assertRedirect();
    accessFixtureWrite($group, fn () => $group->roles()->attach($roleId));
    $this->postJson(route('admin.groups.restore', $group))
        ->assertStatus(423)->assertJsonPath('purpose', 'admin.groups.restore');
    $this->postJson(route('admin.groups.bulk'), ['action' => 'restore', 'ids' => [$group->public_id]])
        ->assertStatus(423)->assertJsonPath('purpose', 'admin.groups.bulk');
    expect($group->fresh()->trashed())->toBeTrue();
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
