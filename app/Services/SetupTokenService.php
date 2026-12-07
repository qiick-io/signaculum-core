<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\StaleSettingException;
use SensitiveParameter;

/**
 * Compare-and-set the first-run link through the settings store. Provisioning
 * and permanent closure commit together, so failures leave the link available.
 */
final class SetupTokenService
{
    public const string SETTING_KEY = 'first_owner';

    public const string SETTINGS_GROUP = 'setup';

    private const int TOKEN_LENGTH = 48;

    private const string HASH_ALGORITHM = 'sha256';

    private const int SCHEMA_VERSION = 1;

    public function __construct(private readonly SettingsContract $settings) {}

    public function isClosed(): bool
    {
        return $this->hasUsers() || ($this->state()['is_closed'] ?? false) === true;
    }

    /** Replaces any pending link, storing only its tagged digest and expiration. */
    public function issue(): ?string
    {
        try {
            return DB::transaction(function (): ?string {
                $revision = $this->settings->revision(self::SETTINGS_GROUP);

                if ($this->isClosed()) {
                    return null;
                }

                $token = Str::random(self::TOKEN_LENGTH);
                $this->settings->set([self::SETTING_KEY => json_encode([
                    'hash' => hash(self::HASH_ALGORITHM, $token),
                    'alg' => self::HASH_ALGORITHM,
                    'schema_version' => self::SCHEMA_VERSION,
                    'expires_at' => now()->addHour()->getTimestamp(),
                ], JSON_THROW_ON_ERROR)], expectedRevision: $revision);

                return $token;
            }, attempts: 3);
        } catch (StaleSettingException) {
            // Another command issued or claimed the link after we read it.
            return null;
        }
    }

    /** The setup form and empty submissions use the same installation name. */
    public function defaultOrganisationName(): string
    {
        $instanceName = str(config()->string('app.name'))->trim()->substr(0, 255)->toString();

        return $instanceName !== '' ? $instanceName : 'Signaculum';
    }

    public function isValid(#[SensitiveParameter] mixed $token): bool
    {
        return is_string($token) && strlen($token) === self::TOKEN_LENGTH
            && $this->matches($this->state(), $token) && ! $this->hasUsers();
    }

    /**
     * Lock the settings revision before provisioning so only one claim can succeed.
     *
     * @param  Closure(): User  $provision
     */
    public function claim(Closure $provision, #[SensitiveParameter] string $token): ?User
    {
        try {
            return DB::transaction(function () use ($provision, $token): ?User {
                $revision = $this->settings->revision(self::SETTINGS_GROUP);

                if (! $this->isValid($token)) {
                    return null;
                }

                $this->settings->set([self::SETTING_KEY => '{"is_closed":true}'], expectedRevision: $revision);

                return $provision();
            }, attempts: 3);
        } catch (StaleSettingException) {
            return null;
        }
    }

    /** @param array<string, mixed> $state */
    private function matches(array $state, #[SensitiveParameter] string $token): bool
    {
        return is_string($state['hash'] ?? null)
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

    /** @return array<string, mixed> */
    private function state(): array
    {
        $secret = $this->settings->secret(self::SETTING_KEY)?->reveal();
        $state = $secret === null ? null : json_decode($secret, true, flags: JSON_THROW_ON_ERROR);

        return is_array($state) ? $state : [];
    }
}
