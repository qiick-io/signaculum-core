<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Data\ApiKeyData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\PermissionEnum;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\ApiKeyEffectiveAccessService;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Account → API keys as the console page receives it: every listed field, newest key first, and
 * the confirmation each action shows.
 */
beforeEach(function (): void {
    $this->freezeSecond();
    $this->admin = User::factory()->instanceAdmin()->create();
});

function consoleKey(User $admin, string $name): ApiKey
{
    return app(CreateApiKeyAction::class)
        ->execute($admin, new ApiKeyData($name, [ApiKeyScopeEnum::UsersRead->value], expiresAt: apiKeyExpiry(), ipAllowlist: ['10.0.0.0/8']))
        ->apiKey;
}

it('lists every field of each key, newest first', function (): void {
    $oldestKey = consoleKey($this->admin, 'Oldest');
    $this->travel(1)->hour();
    $sameSecondFirst = consoleKey($this->admin, 'Same second, first');
    $sameSecondSecond = consoleKey($this->admin, 'Same second, second');
    $sameSecondSecond->forceFill([
        'last_used_at' => now(),
        'last_used_ip' => '10.1.2.3',
        'previous_key_valid_until' => now()->addDay(),
        'revoked_at' => now(),
    ])->save();

    $this->actingAs($this->admin)->get(route('settings.api-keys.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/api-keys')
            ->where('availableScopes', ApiKeyScopeEnum::values())
            ->where('perimeter', 'all')
            ->where('hasInstanceAccess', true)
            ->missingFlash('plain_text_api_key')
            ->where('apiKeys.data', [
                [
                    'uuid' => $sameSecondSecond->public_id,
                    'name' => 'Same second, second',
                    'key_prefix' => $sameSecondSecond->key_prefix,
                    'scopes' => [ApiKeyScopeEnum::UsersRead->value],
                    'effective_access' => app(ApiKeyEffectiveAccessService::class)->forKey($sameSecondSecond->refresh()),
                    'is_active' => false,
                    'expires_at' => apiKeyExpiry()->toIso8601String(),
                    'last_used_at' => now()->toIso8601String(),
                    'last_used_ip' => '10.1.2.3',
                    'previous_key_valid_until' => now()->addDay()->toIso8601String(),
                    'revoked_at' => now()->toIso8601String(),
                    'created_at' => now()->toIso8601String(),
                    'organisation_id' => null,
                ],
                [
                    'uuid' => $sameSecondFirst->public_id,
                    'name' => 'Same second, first',
                    'key_prefix' => $sameSecondFirst->key_prefix,
                    'scopes' => [ApiKeyScopeEnum::UsersRead->value],
                    'effective_access' => app(ApiKeyEffectiveAccessService::class)->forKey($sameSecondFirst->refresh()),
                    'is_active' => true,
                    'expires_at' => apiKeyExpiry()->toIso8601String(),
                    'last_used_at' => null,
                    'last_used_ip' => null,
                    'previous_key_valid_until' => null,
                    'revoked_at' => null,
                    'created_at' => now()->toIso8601String(),
                    'organisation_id' => null,
                ],
                [
                    'uuid' => $oldestKey->public_id,
                    'name' => 'Oldest',
                    'key_prefix' => $oldestKey->key_prefix,
                    'scopes' => [ApiKeyScopeEnum::UsersRead->value],
                    'effective_access' => app(ApiKeyEffectiveAccessService::class)->forKey($oldestKey->refresh()),
                    'is_active' => true,
                    'expires_at' => $oldestKey->expires_at->toIso8601String(),
                    'last_used_at' => null,
                    'last_used_ip' => null,
                    'previous_key_valid_until' => null,
                    'revoked_at' => null,
                    'created_at' => now()->subHour()->toIso8601String(),
                    'organisation_id' => null,
                ],
            ]));
});

it('previews the selected scopes and refuses to preview outside the issuer boundary', function (): void {
    $this->actingAs($this->admin)->getJson(route('admin.api-keys.effective-access', ['scopes' => ['users:read']]))
        ->assertOk()
        ->assertHeaderContains('Cache-Control', 'no-store')
        ->assertJsonPath('can', 'This key can list and view users.')
        ->assertJsonPath('cannot', fn (string $summary): bool => str_contains($summary, 'create users'));

    $this->getJson(route('admin.api-keys.effective-access', ['organisation_id' => '018fc53e-318e-7570-a7bb-1ce145adc245']))
        ->assertUnprocessable()->assertJsonValidationErrors('organisation_id');
    expect(ApiKey::query()->count())->toBe(0);
});

it('searches and paginates API keys by name', function (): void {
    foreach (range(1, 11) as $number) {
        consoleKey($this->admin, 'Integration '.$number);
    }

    consoleKey($this->admin, 'Backups');

    $this->actingAs($this->admin)
        ->get(route('settings.api-keys.index', ['search' => 'Integration', 'per_page' => 10, 'page' => 2]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('search', 'Integration')
            ->where('hasApiKeys', true)
            ->where('apiKeys.total', 11)
            ->where('apiKeys.per_page', 10)
            ->has('apiKeys.data', 1)
            ->where('apiKeys.data.0.name', 'Integration 1'));
});

it('filters installation and organisation keys on the account console', function (): void {
    $installationKey = consoleKey($this->admin, 'Instance integration');
    $organisation = createOrganisationWithOwner($this->admin);

    $this->actingAs($this->admin)
        ->post(route('admin.api-keys.store'), [
            'name' => 'Organisation integration',
            'organisation_id' => $organisation->id,
            'scopes' => [ApiKeyScopeEnum::UsersRead->value],
            'expires_at' => apiKeyExpiryInput(),
        ])
        ->assertRedirect(route('settings.api-keys.index', ['perimeter' => 'organisation']));

    $this->get(route('settings.api-keys.index', ['perimeter' => 'organisation']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('perimeter', 'organisation')
            ->where('hasInstanceAccess', true)
            ->has('apiKeys.data', 1)
            ->where('apiKeys.data.0.name', 'Organisation integration')
            ->hasFlash('plain_text_api_key'));

    $this->get(route('settings.api-keys.index', ['perimeter' => 'installation']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('perimeter', 'installation')
            ->has('apiKeys.data', 1)
            ->where('apiKeys.data.0.uuid', $installationKey->public_id)
            ->missingFlash('plain_text_api_key'));

    $this->get(route('admin.api-keys.index'))
        ->assertRedirect(route('settings.api-keys.index'));

    $organisationKey = ApiKey::query()->where('organisation_id', $organisation->id)->sole();
    $this->put(route('admin.api-keys.secret.update', $organisationKey), ['expires_at' => apiKeyExpiryInput()])
        ->assertRedirect(route('settings.api-keys.index', ['perimeter' => 'organisation']));
    $this->get(route('settings.api-keys.index', ['perimeter' => 'organisation']))
        ->assertInertia(fn (Assert $page) => $page->hasFlash('issued_api_key.reason', 'rotated'));
    $this->delete(route('admin.api-keys.destroy', $organisationKey))
        ->assertRedirect(route('settings.api-keys.index', ['perimeter' => 'organisation']));

    expect($organisationKey->fresh()?->isRevoked())->toBeTrue();
});

it('keeps the organisation boundary for non-instance managers on the account console', function (): void {
    $owner = User::factory()->create();
    $owner->givePermissionTo(PermissionEnum::CanShowApiKeys->value, PermissionEnum::CanManageApiKeys->value);
    $organisation = createOrganisationWithOwner($owner);
    consoleKey($this->admin, 'Instance integration');
    $otherOrganisation = createOrganisationWithOwner($this->admin);

    foreach ([[$owner, $organisation], [$this->admin, $otherOrganisation]] as [$issuer, $boundary]) {
        app(CreateApiKeyAction::class)->execute($issuer, new ApiKeyData(
            'Organisation integration', [ApiKeyScopeEnum::UsersRead->value], apiKeyExpiry(), organisationId: $boundary->id,
        ));
    }

    $this->actingAs($owner)->get(route('admin.api-keys.index'))
        ->assertRedirect(route('settings.api-keys.index'));
    $this->get(route('settings.organisation-api-keys.index'))
        ->assertRedirect(route('settings.api-keys.index', ['perimeter' => 'organisation']));
    $this->get(route('settings.api-keys.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('hasInstanceAccess', false)
            ->where('perimeter', 'organisation')
            ->has('organisations', 1)
            ->where('organisations.0.id', $organisation->id)
            ->has('apiKeys.data', 1)
            ->where('apiKeys.data.0.uuid', ApiKey::query()->where('organisation_id', $organisation->id)->sole()->public_id));
    $this->actingAs(User::factory()->create())->get(route('settings.api-keys.index'))->assertForbidden();
});

it('confirms creating, rotating and revoking a key', function (): void {
    $this->actingAs($this->admin)
        ->post(route('admin.api-keys.store'), ['name' => 'Toast', 'scopes' => [ApiKeyScopeEnum::UsersRead->value], 'expires_at' => apiKeyExpiryInput()])
        ->assertInertiaFlash('toast.type', 'success')
        ->assertInertiaFlash('toast.message', 'API key created.');

    $apiKey = ApiKey::query()->sole();

    $this->actingAs($this->admin)
        ->put(route('admin.api-keys.secret.update', $apiKey->public_id), ['expires_at' => apiKeyExpiryInput()])
        ->assertInertiaFlash('toast.type', 'success')
        ->assertInertiaFlash('toast.message', 'API key rotated.');

    $this->actingAs($this->admin)
        ->delete(route('admin.api-keys.destroy', $apiKey->public_id))
        ->assertInertiaFlash('toast.type', 'success')
        ->assertInertiaFlash('toast.message', 'API key revoked.');
});

it('refuses to revoke a key for a user who is not an instance admin', function (): void {
    $apiKey = consoleKey($this->admin, 'Kept');

    $this->actingAs(User::factory()->create())
        ->delete(route('admin.api-keys.destroy', $apiKey->public_id))
        ->assertForbidden();

    expect($apiKey->fresh()?->isRevoked())->toBeFalse();
});
