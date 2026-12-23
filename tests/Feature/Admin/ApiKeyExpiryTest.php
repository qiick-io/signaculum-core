<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\RotateApiKeyAction;
use App\Data\ApiKeyData;
use App\Enums\ApiKeyScopeEnum;
use App\Http\Requests\Admin\UpdateApiKeySecretRequest;
use App\Http\Requests\Concerns\ValidatesApiKeyExpiryTrait;
use App\Models\ApiKey;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\ApiKeyLifetimeService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

mutates(ApiKeyLifetimeService::class, UpdateApiKeySecretRequest::class, ValidatesApiKeyExpiryTrait::class);

/**
 * Every Admin API key expires, at most `api.key_max_lifetime_days` (365 by default) after its creation or its
 * last rotation. The console form and a
 * JSON client get a validation error (422); code calling the actions directly gets an exception.
 */
beforeEach(function (): void {
    $this->freezeSecond();
    $this->admin = User::factory()->instanceAdmin()->create();
});

/**
 * @return array<string, mixed>
 */
function apiKeyCreationPayload(array $overrides = []): array
{
    return [...['name' => 'Expiring key', 'scopes' => [ApiKeyScopeEnum::UsersRead->value]], ...$overrides];
}

function issuedKeyToRotate(User $admin): ApiKey
{
    return app(CreateApiKeyAction::class)
        ->execute($admin, new ApiKeyData('Rotating', [ApiKeyScopeEnum::UsersRead->value], expiresAt: apiKeyExpiry()))
        ->apiKey;
}

it('refuses a key without an expiry', function (): void {
    $this->actingAs($this->admin)
        ->postJson(route('admin.api-keys.store'), apiKeyCreationPayload())
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['expires_at' => 'Every API key needs an expiry date.']);

    $this->actingAs($this->admin)
        ->post(route('admin.api-keys.store'), apiKeyCreationPayload(['expires_at' => '']))
        ->assertSessionHasErrors('expires_at');

    expect(ApiKey::query()->count())->toBe(0);
});

it('refuses a key that expires after the maximum lifetime', function (): void {
    $this->actingAs($this->admin)
        ->postJson(route('admin.api-keys.store'), apiKeyCreationPayload([
            'expires_at' => now()->addDays(365)->addSecond()->toDateTimeString(),
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['expires_at' => 'An API key may last at most 365 days.']);

    $this->actingAs($this->admin)
        ->post(route('admin.api-keys.store'), apiKeyCreationPayload(['expires_at' => now()->addDays(366)->toDateString()]))
        ->assertSessionHasErrors('expires_at');

    expect(ApiKey::query()->count())->toBe(0);
});

it('accepts a key that expires exactly at the maximum lifetime', function (): void {
    $this->actingAs($this->admin)
        ->post(route('admin.api-keys.store'), apiKeyCreationPayload(['expires_at' => now()->addDays(365)->toDateTimeString()]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('settings.api-keys.index', ['perimeter' => 'installation']));

    expect(ApiKey::query()->sole()->expires_at->equalTo(now()->addDays(365)))->toBeTrue();
});

it('accepts the latest date the console form proposes', function (): void {
    $this->travelTo(now()->setTime(23, 59, 59));

    $this->actingAs($this->admin)->get(route('settings.api-keys.index'))
        ->assertInertia(fn ($page) => $page
            ->where('expiryDays.default', 90)
            ->where('expiryDays.maximum', 365));

    $this->actingAs($this->admin)
        ->post(route('admin.api-keys.store'), apiKeyCreationPayload(['expires_at' => now()->addDays(365)->toDateString()]))
        ->assertSessionHasNoErrors();

    expect(ApiKey::query()->count())->toBe(1);
});

it('reads the maximum lifetime from configuration', function (): void {
    config(['api.key_max_lifetime_days' => 30]);

    $this->actingAs($this->admin)
        ->postJson(route('admin.api-keys.store'), apiKeyCreationPayload(['expires_at' => now()->addDays(31)->toDateTimeString()]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['expires_at' => 'An API key may last at most 30 days.']);

    $this->actingAs($this->admin)
        ->postJson(route('admin.api-keys.store'), apiKeyCreationPayload(['expires_at' => now()->addDays(30)->toDateTimeString()]))
        ->assertRedirect(route('settings.api-keys.index', ['perimeter' => 'installation']));
});

it('refuses an expiry outside the lifetime even when called from code', function (CarbonImmutable $expiresAt): void {
    app(CreateApiKeyAction::class)->execute(
        $this->admin,
        new ApiKeyData('From code', [ApiKeyScopeEnum::UsersRead->value], expiresAt: $expiresAt),
    );
})->throws(InvalidArgumentException::class)->with([
    'past the maximum' => fn (): CarbonImmutable => CarbonImmutable::now()->addDays(365)->addSecond(),
    'now' => fn (): CarbonImmutable => CarbonImmutable::now(),
    'in the past' => fn (): CarbonImmutable => CarbonImmutable::now()->subDay(),
]);

it('sets the expiry chosen at rotation, up to the maximum counted from the rotation', function (): void {
    $apiKey = issuedKeyToRotate($this->admin);
    $this->travel(20)->days();

    $this->actingAs($this->admin)
        ->put(route('admin.api-keys.secret.update', $apiKey->public_id), ['expires_at' => now()->addDays(365)->toDateTimeString()])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('settings.api-keys.index', ['perimeter' => 'installation']));

    expect($apiKey->fresh()?->expires_at->equalTo(now()->addDays(365)))->toBeTrue();
});

it('asks for a new expiry notice only when a rotation changes the expiry', function (int $addedDays, bool $isNoticeKept): void {
    $apiKey = issuedKeyToRotate($this->admin);
    $apiKey->forceFill(['expiry_notified_at' => now()])->save();

    app(RotateApiKeyAction::class)->execute($apiKey, $this->admin, CarbonImmutable::instance($apiKey->expires_at)->addDays($addedDays));

    expect($apiKey->fresh()?->expiry_notified_at !== null)->toBe($isNoticeKept);
})->with(['same expiry' => [0, true], 'later expiry' => [1, false]]);

it('refuses a rotation without an expiry or past the maximum', function (array $payload, string $message): void {
    $apiKey = issuedKeyToRotate($this->admin);
    $keyHashBefore = $apiKey->key_hash;

    $this->actingAs($this->admin)
        ->putJson(route('admin.api-keys.secret.update', $apiKey->public_id), $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['expires_at' => $message]);

    expect($apiKey->fresh()?->key_hash)->toBe($keyHashBefore)
        ->and($apiKey->fresh()?->expires_at->equalTo(apiKeyExpiry()))->toBeTrue();
})->with([
    'no expiry' => [[], 'Every API key needs an expiry date.'],
    'past the maximum' => [fn (): array => ['expires_at' => now()->addDays(365)->addSecond()->toDateTimeString()], 'An API key may last at most 365 days.'],
]);

it('refuses a rotation past the maximum even when called from code', function (): void {
    $apiKey = issuedKeyToRotate($this->admin);

    app(RotateApiKeyAction::class)->execute($apiKey, $this->admin, CarbonImmutable::now()->addDays(366));
})->throws(InvalidArgumentException::class, 'An API key may last at most 365 days.');

it('refuses to boot with a lifetime above the 365-day ceiling or below one day', function (mixed $configuredDays): void {
    config(['api.key_max_lifetime_days' => $configuredDays]);

    expect(fn () => app(ApiKeyLifetimeService::class)->maximumLifetimeDays())
        ->toThrow(RuntimeException::class, 'API_KEY_MAX_LIFETIME_DAYS must be a whole number of days from 1 to 365.')
        ->and(fn () => (new AppServiceProvider(app()))->boot())
        ->toThrow(RuntimeException::class, 'API_KEY_MAX_LIFETIME_DAYS must be a whole number of days from 1 to 365.');
})->with([
    'above the ceiling' => 366,
    'zero' => 0,
    'negative' => -5,
    'not a number' => 'ninety',
]);

it('accepts a lower lifetime and the ceiling itself', function (): void {
    config(['api.key_max_lifetime_days' => 1]);
    $lifetime = app(ApiKeyLifetimeService::class);

    expect($lifetime->maximumLifetimeDays())->toBe(1)
        ->and($lifetime->latestExpiryFor(CarbonImmutable::now())->equalTo(now()->addDay()))->toBeTrue();

    config(['api.key_max_lifetime_days' => 365]);

    expect($lifetime->maximumLifetimeDays())->toBe(ApiKeyLifetimeService::MAXIMUM_LIFETIME_DAYS);
});

/**
 * The same instant, written with an offset; the extremes are UTC−12 and UTC+14, and +23:59 is
 * the largest offset ISO 8601 parsing accepts.
 *
 * @return array<string, array{string}>
 */
dataset('expiry offsets', [
    'UTC+23:59' => ['+23:59'],
    'UTC+14:00' => ['+14:00'],
    'UTC−12:00' => ['-12:00'],
    'UTC−23:59' => ['-23:59'],
]);

it('checks and stores an expiry sent with an offset as the same instant, at creation', function (string $offset): void {
    $atTheLimit = now()->addDays(365)->setTimezone($offset)->toIso8601String();
    $pastTheLimit = now()->addDays(365)->addSecond()->setTimezone($offset)->toIso8601String();

    $this->actingAs($this->admin)
        ->postJson(route('admin.api-keys.store'), apiKeyCreationPayload(['expires_at' => $pastTheLimit]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['expires_at' => 'An API key may last at most 365 days.']);

    $this->actingAs($this->admin)
        ->post(route('admin.api-keys.store'), apiKeyCreationPayload(['expires_at' => $atTheLimit]))
        ->assertSessionHasNoErrors();

    expect(DB::table('api_keys')->value('expires_at'))->toBe(now()->addDays(365)->utc()->format('Y-m-d H:i:s'));
})->with('expiry offsets');

it('checks and stores an expiry sent with an offset as the same instant, at rotation', function (string $offset): void {
    $apiKey = issuedKeyToRotate($this->admin);

    $this->actingAs($this->admin)
        ->putJson(route('admin.api-keys.secret.update', $apiKey->public_id), [
            'expires_at' => now()->addDays(365)->addSecond()->setTimezone($offset)->toIso8601String(),
        ])
        ->assertUnprocessable();

    $this->actingAs($this->admin)
        ->put(route('admin.api-keys.secret.update', $apiKey->public_id), [
            'expires_at' => now()->addDays(365)->setTimezone($offset)->toIso8601String(),
        ])
        ->assertSessionHasNoErrors();

    $rotation = Activity::query()->where('log_name', 'api-keys')->where('event', 'rotated')->sole();

    expect(DB::table('api_keys')->where('id', $apiKey->getKey())->value('expires_at'))->toBe(now()->addDays(365)->utc()->format('Y-m-d H:i:s'))
        ->and($rotation->properties?->get('expires_at'))->toBe(now()->addDays(365)->utc()->toIso8601String());
})->with('expiry offsets');

it('stores the instant checked when code passes an expiry with an offset', function (string $offset): void {
    config(['app.timezone' => 'Pacific/Auckland']);
    $created = app(CreateApiKeyAction::class)->execute(
        $this->admin,
        new ApiKeyData('From code', [ApiKeyScopeEnum::UsersRead->value], expiresAt: CarbonImmutable::now()->addDays(365)->setTimezone($offset)),
    );
    $rotated = app(RotateApiKeyAction::class)->execute(
        $created->apiKey,
        $this->admin,
        CarbonImmutable::now()->addDays(89)->setTimezone($offset),
    );

    expect($rotated->apiKey->fresh()?->expires_at->equalTo(now()->addDays(89)))->toBeTrue()
        ->and(fn () => app(CreateApiKeyAction::class)->execute(
            $this->admin,
            new ApiKeyData('Too long', [ApiKeyScopeEnum::UsersRead->value], expiresAt: CarbonImmutable::now()->addDays(365)->addSecond()->setTimezone($offset)),
        ))->toThrow(InvalidArgumentException::class);
})->with('expiry offsets');

it('refuses an expiry that is not a date', function (): void {
    $this->actingAs($this->admin)
        ->postJson(route('admin.api-keys.store'), apiKeyCreationPayload(['expires_at' => 'next quarter']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['expires_at' => 'The expires at field must be a valid date.']);
});

it('defaults to a 90-day suggestion under a 365-day ceiling and honours lower ceilings', function (): void {
    $lifetime = app(ApiKeyLifetimeService::class);
    config(['api' => Arr::except(config('api'), 'key_max_lifetime_days')]);

    expect($lifetime->maximumLifetimeDays())->toBe(365)
        ->and($lifetime->defaultExpiryFor(CarbonImmutable::now())->equalTo(now()->addDays(90)))->toBeTrue();

    config(['api.key_max_lifetime_days' => '30']);

    expect($lifetime->maximumLifetimeDays())->toBe(30)
        ->and($lifetime->defaultExpiryFor(CarbonImmutable::now())->equalTo(now()->addDays(30)))->toBeTrue();
});
