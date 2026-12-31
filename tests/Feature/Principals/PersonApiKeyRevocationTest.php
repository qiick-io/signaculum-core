<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\DeactivateUserAction;
use App\Actions\ReactivateUserAction;
use App\Actions\ResetUserTwoFactorAction;
use App\Data\ApiKeyData;
use App\Enums\ApiKeyScopeEnum;
use App\Models\ApiKey;
use App\Models\Principal;
use App\Models\User;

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

    app(ResetUserTwoFactorAction::class)->execute($person);

    expect(ApiKey::query()->findOrFail($ownKey->getKey())->revocation_reason)->toBe('two_factor_reset')
        ->and(ApiKey::query()->findOrFail($instanceKey->getKey())->revoked_at)->toBeNull();
});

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
