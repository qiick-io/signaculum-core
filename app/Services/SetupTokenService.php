<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Stores the first-run link in a private settings row. Provisioning and permanent
 * closure commit together, so failures leave the link available for retry.
 */
final class SetupTokenService
{
    private const int TOKEN_LENGTH = 48;

    private const string HASH_ALGORITHM = 'sha256';

    private const int SCHEMA_VERSION = 1;

    private const array STATE_SETTING = [
        'scope' => SettingsRepositoryService::SCOPE_INSTANCE,
        'scope_id' => '',
        'group' => 'setup',
        'key' => 'first_owner',
    ];

    public function isClosed(): bool
    {
        return $this->state()->first()?->value === true || $this->hasUsers();
    }

    /** Replaces any pending link, storing only its digest and expiration. */
    public function issue(): ?string
    {
        return $this->withLockedState(function (Setting $setting): ?string {
            if ($setting->value === true || $this->hasUsers()) {
                return null;
            }

            $token = Str::random(self::TOKEN_LENGTH);
            $setting->update(['value' => [
                'hash' => hash(self::HASH_ALGORITHM, $token),
                'alg' => self::HASH_ALGORITHM,
                'schema_version' => self::SCHEMA_VERSION,
                'expires_at' => now()->addHour()->getTimestamp(),
            ]]);

            return $token;
        });
    }

    public function isValid(#[SensitiveParameter] mixed $token): bool
    {
        return is_string($token) && strlen($token) === self::TOKEN_LENGTH
            && $this->matches($this->state()->first()?->value, $token) && ! $this->hasUsers();
    }

    /**
     * Rechecks the link under the write lock immediately before provisioning.
     *
     * @param  Closure(): User  $provision
     */
    public function claim(Closure $provision, #[SensitiveParameter] string $token): ?User
    {
        return $this->withLockedState(function (Setting $setting) use ($provision, $token): ?User {
            if (! $this->matches($setting->value, $token) || $this->hasUsers()) {
                return null;
            }

            $owner = $provision();
            $setting->update(['value' => true]);

            return $owner;
        });
    }

    private function matches(mixed $state, #[SensitiveParameter] string $token): bool
    {
        return is_array($state) && is_string($state['hash'] ?? null)
            && ($state['alg'] ?? null) === self::HASH_ALGORITHM
            && ($state['schema_version'] ?? null) === self::SCHEMA_VERSION
            && is_int($state['expires_at'] ?? null) && $state['expires_at'] > now()->getTimestamp()
            && hash_equals($state['hash'], hash(self::HASH_ALGORITHM, $token));
    }

    private function hasUsers(): bool
    {
        // Erasure keeps a soft-deleted tombstone, which also closes setup.
        return User::withTrashed()->useWritePdo()->exists();
    }

    /** @return Builder<Setting> */
    private function state(): Builder
    {
        return Setting::query()->useWritePdo()->where(self::STATE_SETTING);
    }

    /**
     * The upsert takes SQLite's write lock before reading. MySQL and PostgreSQL
     * serialize issuance and claims on the same unique row.
     *
     * @template TResult
     *
     * @param  Closure(Setting): TResult  $operation
     * @return TResult
     */
    private function withLockedState(Closure $operation): mixed
    {
        return DB::transaction(function () use ($operation): mixed {
            Setting::query()->toBase()->upsert(
                [self::STATE_SETTING],
                array_keys(self::STATE_SETTING),
                ['key'],
            );

            return $operation($this->state()->lockForUpdate()->firstOrFail());
        }, attempts: 3);
    }
}
