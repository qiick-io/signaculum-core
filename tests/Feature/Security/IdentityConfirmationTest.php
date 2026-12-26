<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\OrganisationInvitation;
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
it('requires recent identity for a personal export and expires it after five minutes', function (): void {
    $account = User::factory()->create();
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
    $this->postJson(route('access.step-up.verify'), [
        'attempt' => $attempt,
        'password' => 'password',
    ])->assertOk()->assertJsonMissingPath('proof')->assertSessionMissing('auth.password_confirmed_at');

    $this->getJson(route('profile.export'))->assertOk();
    $this->travel(301)->seconds();
    $this->getJson(route('profile.export'))->assertStatus(423);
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

    $this->postJson(route('access.step-up.verify'), [
        'attempt' => $attempt,
        'password' => 'test-directory-password',
    ])->assertOk();
    $this->getJson(route('profile.export'))->assertOk();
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
    $this->postJson(route('admin.groups.bulk'), ['action' => 'restore', 'ids' => [$group->id]])
        ->assertStatus(423)->assertJsonPath('purpose', 'admin.groups.bulk');
    expect($group->fresh()->trashed())->toBeTrue();
});

it('requires identity confirmation to deactivate a user or start impersonation', function (): void {
    $account = instanceAdmin();
    $user = User::factory()->create();
    $inactive = User::factory()->inactive()->create();
    $this->actingAs($account)->withSession([Auth::guard('web')->getName() => $account->id]);
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());

    $this->postJson(route('admin.users.impersonation.store', $user))
        ->assertStatus(423)->assertJsonPath('purpose', 'admin.users.impersonation.store');
    $this->assertAuthenticatedAs($account);
    $this->putJson(route('admin.users.activation.update', $inactive), ['is_active' => true])->assertRedirect();
    expect($inactive->fresh()->is_active)->toBeTrue();

    $url = route('admin.users.activation.update', $user);
    $payload = ['is_active' => false];
    $context = $this->putJson($url, $payload)->assertStatus(423)
        ->assertJsonPath('purpose', 'admin.users.activation.update')->json('context');
    expect($user->fresh()->is_active)->toBeTrue();

    $attempt = $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password'])
        ->assertOk()->json('attempt');
    $proof = $this->postJson(route('access.step-up.verify'), ['attempt' => $attempt, 'password' => 'password'])
        ->assertOk()->json('proof');
    $this->putJson($url, $payload, ['X-Step-Up-Proof' => $proof])->assertRedirect();
    expect($user->fresh()->is_active)->toBeFalse();
});

it('requires identity confirmation only when switching off required instance two-factor authentication', function (): void {
    $admin = User::factory()->instanceAdmin()->withTwoFactor()->create();
    $settings = app(SettingsRepositoryService::class);
    $url = route('instance.security.update');
    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => now()->timestamp])
        ->putJson($url, securitySettingsPayload(['two_factor_required' => '1']))->assertRedirect();
    $this->withSession(['auth.password_confirmed_at' => 0]);
    $this->putJson($url, securitySettingsPayload())->assertStatus(423)->assertJsonPath('purpose', 'instance.security.update');
    expect($settings->isTwoFactorRequired())->toBeTrue();

    $this->withIdentityConfirmationFixture()->putJson($url, securitySettingsPayload())->assertRedirect();
    expect($settings->isTwoFactorRequired())->toBeFalse();
});

it('requires identity confirmation to grant a regular group role directly or through membership', function (): void {
    $admin = instanceAdmin();
    $role = Role::findByName(RoleEnum::Admin->value, 'web');
    $group = UserGroup::factory()->create();
    $member = User::factory()->create();
    $this->actingAs($admin);

    $this->postJson(route('admin.groups.store'), ['name' => 'Operators', 'role_ids' => [$role->id]])
        ->assertStatus(423)->assertJsonPath('purpose', 'admin.groups.store');
    $url = route('admin.groups.update', $group);
    $this->putJson($url, ['name' => $group->name, 'role_ids' => [$role->id]])
        ->assertStatus(423)->assertJsonPath('purpose', 'admin.groups.update');
    $this->putJson($url, ['name' => $group->name, 'user_ids' => [$member->id]])->assertRedirect();

    accessFixtureWrite($group, fn () => $group->roles()->attach($role));
    $otherMember = User::factory()->create();
    $this->putJson($url, ['name' => $group->name, 'user_ids' => [$member->id, $otherMember->id]])
        ->assertStatus(423)->assertJsonPath('purpose', 'admin.groups.update');
    expect($group->users()->pluck('users.id')->all())->toBe([$member->id]);
});

it('treats unreadable group assignments as sensitive and rejects them after confirmation', function (string $field, mixed $value): void {
    $this->actingAs(instanceAdmin());
    $group = UserGroup::factory()->create(['name' => 'Original group']);
    $store = fn () => $this->postJson(route('admin.groups.store'), ['name' => 'New group', $field => [$value]]);
    $update = fn () => $this->putJson(route('admin.groups.update', $group), ['name' => 'Edited group', $field => [$value]]);

    $store()->assertStatus(423)->assertJsonPath('purpose', 'admin.groups.store');
    $update()->assertStatus(423)->assertJsonPath('purpose', 'admin.groups.update');

    $this->withIdentityConfirmationFixture();
    $store()->assertUnprocessable()->assertJsonValidationErrors($field.'.0');
    $update()->assertUnprocessable()->assertJsonValidationErrors($field.'.0');

    $this->assertDatabaseMissing('user_groups', ['name' => 'New group']);
    expect($group->refresh()->name)->toBe('Original group')
        ->and($group->users()->exists())->toBeFalse()
        ->and($group->roles()->exists())->toBeFalse();
})->with(['role_ids', 'user_ids'])->with([
    'boolean' => [true],
    'float' => [1.5],
    'exponent' => ['1e0'],
    'integer overflow' => [(string) PHP_INT_MAX.'0'],
    'nested array' => [[1]],
]);

it('requires identity confirmation for an organisation administrator to give any membership role or send an invitation', function (): void {
    $owner = User::factory()->create();
    $manager = User::factory()->create();
    $member = User::factory()->create();
    $organisation = sharedOrganisationFixture($owner, $member);
    organisationMembershipFixture(['organisation_id' => $organisation->id, 'user_id' => $manager->id, 'roles' => ['admin']]);
    $invitation = OrganisationInvitation::query()->create([
        'organisation_id' => $organisation->id, 'email' => 'invitee@example.test', 'roles' => ['member'],
        'invited_by_user_id' => $owner->id, 'token_hash' => hash('sha256', 'fixture'), 'expires_at' => now()->addDay(),
    ]);
    $this->actingAs($manager);

    $this->postJson(route('organisations.members.store', $organisation), ['user_id' => $member->id, 'roles' => ['member']])
        ->assertStatus(423)->assertJsonPath('purpose', 'organisations.members.store');
    $this->putJson(route('organisations.members.update', [$organisation, $member]), ['roles' => ['billing']])
        ->assertStatus(423)->assertJsonPath('purpose', 'organisations.members.update');
    $this->postJson(route('organisations.invitations.store', $organisation), ['email' => 'other@example.test', 'roles' => ['member']])
        ->assertStatus(423)->assertJsonPath('purpose', 'organisations.invitations.store');
    $this->putJson(route('organisations.invitations.update', [$organisation, $invitation]))
        ->assertStatus(423)->assertJsonPath('purpose', 'organisations.invitations.update');
    $this->putJson(route('organisations.members.update', [$organisation, $member]), ['roles' => ['owner']])->assertForbidden();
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
