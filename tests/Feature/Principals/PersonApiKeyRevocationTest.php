<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\DeactivateUserAction;
use App\Actions\ReactivateUserAction;
use App\Actions\ResetUserTwoFactorAction;
use App\Actions\UpdateUserAction;
use App\Data\ApiKeyData;
use App\Enums\ApiKeyScopeEnum;
use App\Models\ApiKey;
use App\Models\OidcSession;
use App\Models\Principal;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Passkey;
use Laravel\Passport\Passport;
use ParagonIE\ConstantTime\Base64UrlSafe;

/** A key the person owns through their organisation membership, and an instance key of an admin. */
function personAndInstanceApiKeys(User $person): array
{
    $organisation = createOrganisationWithOwner($person);
    ['apiKey' => $ownKey] = adminApiKey();
    $ownKey->forceFill(['owner_principal_id' => Principal::query()
        ->where('organisation_id', $organisation->getKey())
        ->where('user_id', $person->getKey())
        ->sole()->getKey()])->save();
    ['apiKey' => $instanceKey] = adminApiKey();

    return [$ownKey, $instanceKey];
}

it('revokes the own keys of a deactivated person for good, with the admin as reason and revoker', function (): void {
    $person = User::factory()->create();
    [$ownKey, $instanceKey] = personAndInstanceApiKeys($person);
    $admin = User::factory()->instanceAdmin()->create();

    app(DeactivateUserAction::class)->execute($person, $admin);
    app(ReactivateUserAction::class)->execute($person);

    $ownKey = ApiKey::query()->findOrFail($ownKey->getKey());
    expect($ownKey->revoked_at)->not->toBeNull()
        ->and($ownKey->revocation_reason)->toBe('admin')
        ->and($ownKey->revoked_by)->toBe($admin->getKey())
        ->and(ApiKey::query()->findOrFail($instanceKey->getKey())->revoked_at)->toBeNull();
});

it('revokes, in one deactivation, the own keys and the instance keys of the same admin', function (): void {
    $person = User::factory()->instanceAdmin()->create();
    [$ownKey, $otherAdminInstanceKey] = personAndInstanceApiKeys($person);
    $createdInstanceKey = app(CreateApiKeyAction::class)->execute(
        $person,
        new ApiKeyData('Created by the person', [ApiKeyScopeEnum::UsersRead->value], expiresAt: apiKeyExpiry()),
    )->apiKey;
    $admin = User::factory()->instanceAdmin()->create();

    app(DeactivateUserAction::class)->execute($person, $admin);
    app(ReactivateUserAction::class)->execute($person->fresh() ?? $person);

    foreach ([$ownKey, $createdInstanceKey] as $revokedKey) {
        $revokedKey = ApiKey::query()->findOrFail($revokedKey->getKey());
        expect($revokedKey->revoked_at)->not->toBeNull()
            ->and($revokedKey->revocation_reason)->toBe('admin')
            ->and($revokedKey->revoked_by)->toBe($admin->getKey());
    }

    expect(ApiKey::query()->findOrFail($otherAdminInstanceKey->getKey())->revoked_at)->toBeNull();
});

it('uses the system reason when no person deactivates', function (): void {
    $person = User::factory()->create();
    [$ownKey] = personAndInstanceApiKeys($person);

    app(DeactivateUserAction::class)->execute($person);

    $ownKey = ApiKey::query()->findOrFail($ownKey->getKey());
    expect($ownKey->revocation_reason)->toBe('system')
        ->and($ownKey->revoked_by)->toBeNull();
});

it('revokes the own keys when an admin resets two-factor authentication', function (): void {
    $person = User::factory()->withTwoFactor()->create();
    [$ownKey, $instanceKey] = personAndInstanceApiKeys($person);

    $admin = User::factory()->instanceAdmin()->create();
    app(ResetUserTwoFactorAction::class)->execute($person, $admin);

    expect($ownKey->refresh()->revocation_reason)->toBe('two_factor_reset')
        ->and($ownKey->revoked_by)->toBe($admin->getKey())
        ->and(ApiKey::query()->findOrFail($instanceKey->getKey())->revoked_at)->toBeNull();
});

it('revokes personal keys and ends browser sessions when a password is reset', function (string $path): void {
    $person = User::factory()->create();
    [$ownKey, $instanceKey] = personAndInstanceApiKeys($person);
    ['admin' => $admin, 'plain' => $adminToken] = adminApiKey();
    $password = 'a recovered password long enough';
    $payload = ['email' => $person->email, 'first_name' => $person->first_name, 'password' => $password];

    DB::table('sessions')->insert([
        'id' => 'previous-browser', 'user_id' => $person->id, 'payload' => '', 'last_activity' => now()->timestamp,
    ]);

    match ($path) {
        'email' => $this->post(route('password.update'), [
            ...$payload, 'token' => Password::broker()->createToken($person), 'password_confirmation' => $password,
        ])->assertRedirect(route('login')),
        'admin' => $this->withIdentityConfirmationFixture()->actingAs($admin)
            ->put(route('admin.users.update', $person), $payload)->assertRedirect(route('admin.users.index')),
        'api' => $this->withToken($adminToken)->patchJson(route('api.v1.users.update', $person), $payload)->assertOk(),
        'system' => app(UpdateUserAction::class)->execute($person, $person->first_name, $person->last_name, $person->email, $password),
    };

    $this->assertDatabaseMissing('sessions', ['id' => 'previous-browser']);
    expect($ownKey->refresh()->revoked_at)->not->toBeNull()
        ->and($ownKey->revocation_reason)->toBe($path === 'system' ? 'system' : 'security')
        ->and($ownKey->revoked_by)->toBe(match ($path) {
            'email' => $person->getKey(),
            'system' => null,
            default => $admin->getKey(),
        })
        ->and($instanceKey->refresh()->revoked_at)->toBeNull();
})->with(['email', 'admin', 'api', 'system']);

it('revokes the own keys when a recovery code replaces a lost factor', function (): void {
    $person = User::factory()->instanceAdmin()->withTwoFactor()->create();
    [$ownKey, $instanceKey] = personAndInstanceApiKeys($person);

    $this->post(route('login.store'), ['email' => $person->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'));
    $this->postJson(route('two-factor.login.store'), ['recovery_code' => 'recovery-code-1'])->assertNoContent();
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());

    expect(ApiKey::query()->findOrFail($ownKey->getKey())->revoked_at)->toBeNull();

    $this->deleteJson(route('two-factor.disable'))->assertOk();

    $ownKey = ApiKey::query()->findOrFail($ownKey->getKey());
    expect($ownKey->revocation_reason)->toBe('security')
        ->and($ownKey->revoked_by)->toBe($person->getKey())
        ->and(ApiKey::query()->findOrFail($instanceKey->getKey())->revoked_at)->toBeNull();
});

it('ends the other browser and revokes personal keys and OAuth grants after the replacement passkey is stored', function (): void {
    $person = User::factory()->instanceAdmin()->create();
    [$ownKey] = personAndInstanceApiKeys($person);
    $instanceKey = app(CreateApiKeyAction::class)->execute(
        $person,
        new ApiKeyData('Instance key', [ApiKeyScopeEnum::UsersRead->value], expiresAt: apiKeyExpiry()),
    )->apiKey;
    $lostPasskey = $person->passkeys()->create(['name' => 'Lost key', 'credential_id' => 'lost-key', 'credential' => []]);
    PasskeyRegistered::dispatch($person, $lostPasskey);
    $this->actingAs($person)->withSession([Auth::guard('web')->getName() => $person->id]);
    $currentSession = session()->getId();
    $this->withCredentials()->withCookie(config('session.cookie'), $currentSession);

    DB::table('sessions')->insert([
        ['id' => $currentSession, 'user_id' => $person->id, 'payload' => '', 'last_activity' => now()->timestamp],
        ['id' => 'other-browser', 'user_id' => $person->id, 'payload' => '', 'last_activity' => now()->timestamp],
    ]);
    $otherOidcSession = OidcSession::query()->create([
        'user_id' => $person->id, 'laravel_session_id' => 'other-browser', 'oidc_session_id' => (string) Str::uuid(),
    ]);
    $token = Passport::token()->forceFill([
        'id' => 'recovery-grant', 'user_id' => $person->id, 'client_id' => createOidcClient()->getKey(),
        'scopes' => [], 'revoked' => false, 'expires_at' => now()->addHour(),
    ]);
    $token->save();

    $options = route('passkey.registration-options');
    $context = $this->getJson($options)->assertStatus(423)->json('context');
    $proof = $this->postJson(route('access.step-up.recover-factor'), [
        'context' => $context, 'code' => $person->refresh()->recoveryCodes()[0],
    ])->assertOk()->json('proof');
    $challenge = $this->getJson($options, ['X-Step-Up-Proof' => $proof])->assertOk()->json('options.challenge');

    $this->assertDatabaseHas('sessions', ['id' => 'other-browser']);
    expect($ownKey->refresh()->revoked_at)->toBeNull()->and($token->refresh()->revoked)->toBeFalse();

    // Stub the verifier while exercising the HTTP request, enrollment state and credential write.
    $this->mock(StorePasskey::class)->shouldReceive('__invoke')->once()->andReturnUsing(function (User $user, string $name): Passkey {
        $passkey = $user->passkeys()->create(['name' => $name, 'credential_id' => 'replacement-key', 'credential' => []]);
        PasskeyRegistered::dispatch($user, $passkey);

        return $passkey;
    });
    $credentialId = Base64UrlSafe::encodeUnpadded('replacement-key');
    $this->postJson(route('passkey.store'), [
        'name' => 'Replacement',
        'credential' => [
            'id' => $credentialId, 'rawId' => $credentialId, 'type' => 'public-key',
            'response' => [
                'authenticatorData' => Base64UrlSafe::encodeUnpadded(str_repeat("\0", 32)."\x05".str_repeat("\0", 4)),
                'clientDataJSON' => Base64UrlSafe::encodeUnpadded(json_encode([
                    'type' => 'webauthn.get', 'challenge' => $challenge, 'origin' => config('app.url'),
                ], JSON_THROW_ON_ERROR)),
                'signature' => Base64UrlSafe::encodeUnpadded('test-signature'),
            ],
        ],
    ])->assertSuccessful();

    $this->assertDatabaseHas('sessions', ['id' => $currentSession]);
    $this->assertDatabaseMissing('sessions', ['id' => 'other-browser']);
    expect($otherOidcSession->refresh()->isOpen())->toBeFalse()
        ->and($token->refresh()->revoked)->toBeTrue()
        ->and($ownKey->refresh()->revocation_reason)->toBe('security')
        ->and($ownKey->revoked_by)->toBe($person->getKey())
        ->and($instanceKey->refresh()->revoked_at)->toBeNull();
});
