<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Record the provider Signaculum's existing clients already use for credential attribution. */
return new class extends Migration
{
    private const string PROVIDER = 'users';

    public function getConnection(): ?string
    {
        return $this->connection ?? config('passport.connection');
    }

    public function up(): void
    {
        if (! $this->hasUnambiguousUserProvider()) {
            Log::warning('Passport client provider backfill skipped because the user provider is ambiguous.', ['updated_count' => 0]);

            return;
        }

        $updatedCount = DB::connection($this->getConnection())->table('oauth_clients')
            ->whereNull('provider')
            ->update(['provider' => self::PROVIDER]);

        Log::info('Passport client provider backfill completed.', ['updated_count' => $updatedCount]);
    }

    public function down(): void
    {
        // The stored binding is also used by clients created after this migration.
    }

    /** The verified-email password broker reads the same user model and serves no guard. */
    private function hasUnambiguousUserProvider(): bool
    {
        $providers = config()->array('auth.providers');
        $apiProvider = config('auth.guards.api.provider');

        return $apiProvider === self::PROVIDER
            && (config('mcp-oauth.subject_provider') ?? $apiProvider) === self::PROVIDER
            && config('auth.guards.web.provider') === self::PROVIDER
            && config('auth.providers.users.driver') === 'eloquent'
            && array_diff_key($providers, array_flip([self::PROVIDER, 'password-recovery'])) === []
            && (! array_key_exists('password-recovery', $providers) || (
                config('auth.providers.password-recovery.driver') === 'verified-email'
                && config('auth.providers.password-recovery.model') === config('auth.providers.users.model')
            ))
            && ! array_any(config()->array('auth.guards'), static fn (array $guard): bool => ($guard['provider'] ?? self::PROVIDER) !== self::PROVIDER);
    }
};
