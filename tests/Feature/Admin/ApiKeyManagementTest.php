<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\RevokeApiKeyAction;
use App\Actions\RotateApiKeyAction;
use App\Data\ApiKeyData;
use App\Enums\ApiKeyScopeEnum;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

/**
 * Admin → API keys on the server side: the show-once secret, the audit trail of create, rotate
 * and revoke, and who may manage which key.
 */
function apiKeyIssuingAdmin(): User
{
    return User::factory()->instanceAdmin()->create();
}

it('shows the plain-text key once and stores only its hash', function (): void {
    $admin = apiKeyIssuingAdmin();

    $this->actingAs($admin)
        ->post(route('admin.api-keys.store'), ['name' => 'CI key', 'scopes' => [ApiKeyScopeEnum::UsersRead->value], 'expires_at' => apiKeyExpiryInput()])
        ->assertRedirect(route('settings.api-keys.index', ['perimeter' => 'installation']));

    $firstLoad = $this->actingAs($admin)->get(route('settings.api-keys.index'));
    $plainTextToken = $firstLoad->viewData('page')['flash']['plain_text_api_key'];
    $apiKey = ApiKey::query()->where('name', 'CI key')->sole();

    expect($plainTextToken)->toBeString()->toStartWith($apiKey->key_prefix)
        ->and($apiKey->key_hash)->toBe('$sha256$v=1$'.hash('sha256', $plainTextToken))
        ->and($apiKey->created_by)->toBe($admin->getKey());

    $firstLoad->assertInertia(fn ($page) => $page
        ->missing('plainTextSecret')
        ->hasFlash('plain_text_api_key', $plainTextToken)
        ->hasFlash('issued_api_key', ['name' => 'CI key', 'reason' => 'created']));

    $this->actingAs($admin)->get(route('settings.api-keys.index'))
        ->assertInertia(fn ($page) => $page->missingFlash('plain_text_api_key'));
});

it('never writes the plain-text key to the key row, its attributes or the activity log', function (): void {
    $admin = apiKeyIssuingAdmin();
    $created = app(CreateApiKeyAction::class)->execute($admin, new ApiKeyData('Leak check', [ApiKeyScopeEnum::UsersRead->value], expiresAt: apiKeyExpiry()));
    $rotated = app(RotateApiKeyAction::class)->execute($created->apiKey, $admin, apiKeyExpiry());
    app(RevokeApiKeyAction::class)->execute($rotated->apiKey, $admin);

    $storedRow = json_encode(DB::table('api_keys')->where('id', $created->apiKey->getKey())->first(), JSON_THROW_ON_ERROR);
    $activityRows = json_encode(DB::table('activity_log')->get(), JSON_THROW_ON_ERROR);
    $modelAttributes = json_encode($created->apiKey->fresh()?->getAttributes(), JSON_THROW_ON_ERROR);

    foreach ([$created->plainTextToken, $rotated->plainTextToken] as $plainTextToken) {
        expect($storedRow)->not->toContain($plainTextToken)
            ->and($activityRows)->not->toContain($plainTextToken)
            ->and($modelAttributes)->not->toContain($plainTextToken)
            ->and(json_encode($rotated->apiKey->toArray(), JSON_THROW_ON_ERROR))->not->toContain($plainTextToken);
    }

    expect($activityRows)->not->toContain((string) $created->apiKey->fresh()?->key_hash);
});

it('logs create, rotate and revoke in the api-keys log with the actor', function (): void {
    $admin = apiKeyIssuingAdmin();
    $revoker = apiKeyIssuingAdmin();
    $issuedApiKey = app(CreateApiKeyAction::class)->execute($admin, new ApiKeyData('Audited', [ApiKeyScopeEnum::UsersWrite->value], expiresAt: apiKeyExpiry()));
    app(RotateApiKeyAction::class)->execute($issuedApiKey->apiKey, $admin, apiKeyExpiry());
    $staleKey = ApiKey::query()->findOrFail($issuedApiKey->apiKey->getKey());
    app(RevokeApiKeyAction::class)->execute($issuedApiKey->apiKey, $revoker);
    app(RevokeApiKeyAction::class)->execute($staleKey, $admin);

    expect($issuedApiKey->apiKey->refresh()->revoked_by)->toBe($revoker->getKey());

    $entries = Activity::query()->with(['causer', 'subject'])->where('log_name', 'api-keys')->orderBy('id')->get();

    expect($entries->pluck('event')->all())->toBe(['created', 'rotated', 'revoked']);

    foreach ($entries as $entry) {
        expect($entry->causer?->is($entry->event === 'revoked' ? $revoker : $admin))->toBeTrue()
            ->and($entry->subject?->is($issuedApiKey->apiKey))->toBeTrue()
            ->and($entry->properties?->get('name'))->toBe('Audited')
            ->and($entry->properties?->get('scopes'))->toBe([ApiKeyScopeEnum::UsersWrite->value]);
    }
});

it('rotates a key in place: same row, prefix, scopes and audit trail', function (): void {
    $admin = apiKeyIssuingAdmin();
    $issuedApiKey = app(CreateApiKeyAction::class)->execute($admin, new ApiKeyData('Rotating', [ApiKeyScopeEnum::UsersRead->value], expiresAt: apiKeyExpiry()));
    $before = $issuedApiKey->apiKey->fresh();
    $this->freezeSecond();

    $this->actingAs($admin)->put(route('admin.api-keys.secret.update', $issuedApiKey->apiKey->public_id), ['expires_at' => apiKeyExpiryInput()])
        ->assertRedirect(route('settings.api-keys.index', ['perimeter' => 'installation']));

    $after = $issuedApiKey->apiKey->fresh();
    $page = $this->actingAs($admin)->get(route('settings.api-keys.index'));
    $page->assertInertia(fn ($page) => $page->hasFlash('issued_api_key', [
        'name' => 'Rotating',
        'reason' => 'rotated',
        'previous_secret_valid_until' => $after?->previous_key_valid_until?->toIso8601String(),
    ]));

    expect(ApiKey::query()->count())->toBe(1)
        ->and($after?->public_id)->toBe($before?->public_id)
        ->and($after?->key_prefix)->toBe($before?->key_prefix)
        ->and($after?->scopes)->toBe($before?->scopes)
        ->and($after?->key_hash)->not->toBe($before?->key_hash)
        ->and($after?->previous_key_hash)->toBe($before?->key_hash)
        ->and($after?->previous_key_valid_until?->equalTo(now()->addHours(24)))->toBeTrue()
        ->and($page->viewData('page')['flash']['plain_text_api_key'])->toStartWith((string) $before?->key_prefix);
});

it('refuses to rotate a revoked or expired key', function (array $keyState): void {
    $admin = apiKeyIssuingAdmin();
    $issuedApiKey = app(CreateApiKeyAction::class)->execute($admin, new ApiKeyData('Dead', [ApiKeyScopeEnum::UsersRead->value], expiresAt: apiKeyExpiry()));
    $issuedApiKey->apiKey->forceFill($keyState)->saveQuietly();
    $keyHashBefore = $issuedApiKey->apiKey->key_hash;

    $this->actingAs($admin)->put(route('admin.api-keys.secret.update', $issuedApiKey->apiKey->public_id), ['expires_at' => apiKeyExpiryInput()])->assertForbidden();

    expect($issuedApiKey->apiKey->fresh()?->key_hash)->toBe($keyHashBefore);
})->with([
    'revoked' => fn (): array => ['revoked_at' => now()->subMinute()],
    'expired' => fn (): array => ['expires_at' => now()->subMinute()],
]);

it('lets any instance admin rotate or revoke an instance_service key', function (): void {
    $owner = apiKeyIssuingAdmin();
    $otherAdmin = apiKeyIssuingAdmin();
    $issuedApiKey = app(CreateApiKeyAction::class)->execute($owner, new ApiKeyData('Mine', [ApiKeyScopeEnum::UsersRead->value], expiresAt: apiKeyExpiry()));

    $this->actingAs($otherAdmin)->put(route('admin.api-keys.secret.update', $issuedApiKey->apiKey->public_id), ['expires_at' => apiKeyExpiryInput()])
        ->assertRedirect(route('settings.api-keys.index', ['perimeter' => 'installation']));

    expect($issuedApiKey->apiKey->fresh()?->isActive())->toBeTrue();

    $this->actingAs($otherAdmin)->delete(route('admin.api-keys.destroy', $issuedApiKey->apiKey->public_id))
        ->assertRedirect(route('settings.api-keys.index', ['perimeter' => 'installation']));

    expect($issuedApiKey->apiKey->fresh()?->isRevoked())->toBeTrue();
});

it('refuses key management to users who are not instance admins', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('settings.api-keys.index'))->assertForbidden();
    $this->actingAs($user)
        ->post(route('admin.api-keys.store'), ['name' => 'Sneaky', 'scopes' => [ApiKeyScopeEnum::UsersRead->value]])
        ->assertForbidden();

    expect(ApiKey::query()->count())->toBe(0);
});

it('never issues a key with a scope its issuer does not hold', function (): void {
    $user = User::factory()->create();

    app(CreateApiKeyAction::class)->execute($user, new ApiKeyData('Escalation', [ApiKeyScopeEnum::UsersWrite->value], expiresAt: apiKeyExpiry()));
})->throws(AuthorizationException::class);

it('never issues a key with no scope or an unknown scope, even from code', function (array $scopes): void {
    app(CreateApiKeyAction::class)->execute(apiKeyIssuingAdmin(), new ApiKeyData('Broken', $scopes, expiresAt: apiKeyExpiry()));
})->throws(InvalidArgumentException::class)->with([
    'no scope' => [[]],
    'unknown scope' => [['api-keys:write']],
]);

it('rejects invalid input at the trust boundary', function (array $payload, string $invalidField): void {
    $this->actingAs(apiKeyIssuingAdmin())
        ->post(route('admin.api-keys.store'), [...['name' => 'Key', 'scopes' => [ApiKeyScopeEnum::UsersRead->value], 'expires_at' => apiKeyExpiryInput()], ...$payload])
        ->assertSessionHasErrors($invalidField);

    expect(ApiKey::query()->count())->toBe(0);
})->with([
    'no scopes' => [['scopes' => []], 'scopes'],
    'unknown scope' => [['scopes' => ['users:admin']], 'scopes.0'],
    'scope outside the vocabulary' => [['scopes' => ['*']], 'scopes.0'],
    'expiry in the past' => [['expires_at' => '2020-01-01'], 'expires_at'],
    'malformed ip' => [['ip_allowlist' => '10.0.0.1, not-an-ip'], 'ip_allowlist'],
    'cidr prefix too long' => [['ip_allowlist' => '10.0.0.0/33'], 'ip_allowlist'],
    'zero rate limit' => [['rate_limit_per_minute' => 0], 'rate_limit_per_minute'],
]);

it('stores one scope per resource and the optional restrictions', function (): void {
    $this->actingAs(apiKeyIssuingAdmin())->post(route('admin.api-keys.store'), [
        'name' => 'Restricted',
        'scopes' => [ApiKeyScopeEnum::UsersRead->value, ApiKeyScopeEnum::UsersWrite->value, ApiKeyScopeEnum::OrganisationsRead->value],
        'expires_at' => now()->addMonth()->toDateTimeString(),
        'ip_allowlist' => "10.0.0.0/8,\n2001:db8::/32",
        'rate_limit_per_minute' => 30,
    ])->assertSessionHasNoErrors();

    $apiKey = ApiKey::query()->sole();

    expect($apiKey->scopes)->toBe([ApiKeyScopeEnum::UsersWrite->value, ApiKeyScopeEnum::OrganisationsRead->value])
        ->and($apiKey->ip_allowlist)->toBe(['10.0.0.0/8', '2001:db8::/32'])
        ->and($apiKey->rate_limit_per_minute)->toBe(30)
        ->and($apiKey->expires_at->isFuture())->toBeTrue();
});

it('revokes a key and keeps the row', function (): void {
    $admin = apiKeyIssuingAdmin();
    $issuedApiKey = app(CreateApiKeyAction::class)->execute($admin, new ApiKeyData('Gone', [ApiKeyScopeEnum::UsersRead->value], expiresAt: apiKeyExpiry()));

    $this->actingAs($admin)->delete(route('admin.api-keys.destroy', $issuedApiKey->apiKey->public_id))
        ->assertRedirect(route('settings.api-keys.index', ['perimeter' => 'installation']));

    expect($issuedApiKey->apiKey->fresh()?->revoked_at)->not->toBeNull();

    $this->actingAs($admin)->delete(route('admin.api-keys.destroy', $issuedApiKey->apiKey->public_id));

    expect(Activity::query()->where('log_name', 'api-keys')->where('event', 'revoked')->count())->toBe(1);
});

it('answers 404 for an api key route key that is not a uuid', function (): void {
    $admin = apiKeyIssuingAdmin();

    $this->actingAs($admin)
        ->delete(route('admin.api-keys.destroy', 'not-a-uuid'))
        ->assertNotFound();
});
