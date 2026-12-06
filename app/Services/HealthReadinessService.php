<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Readiness checks for the database and authentication configuration.
 *
 * Redis is not checked: the default install uses the database for cache, queue
 * and sessions. A failing probe returns `fail` and never the exception text,
 * which can contain a connection string.
 */
final class HealthReadinessService
{
    public const int MINIMUM_SECRET_BYTES = 32;

    /**
     * @return array<string, string> check name => `ok` or `fail`
     */
    public function run(): array
    {
        return [
            'database' => $this->database(),
            ...$this->authenticationSecrets(),
        ];
    }

    /** @return array{OIDC_TOKEN_ENCRYPTION_KEY: 'ok'|'fail', PASSKEYS_USER_HANDLE_SECRET: 'ok'|'fail'} */
    public function authenticationSecrets(): array
    {
        return [
            'OIDC_TOKEN_ENCRYPTION_KEY' => $this->secretStatus(config('oidc.token_encryption_key')),
            'PASSKEYS_USER_HANDLE_SECRET' => $this->secretStatus(config('fortify.passkeys.user_handle_secret')),
        ];
    }

    public function database(): string
    {
        try {
            DB::connection()->getPdo();
            DB::select('select 1');

            return 'ok';
        } catch (Throwable) {
            return 'fail';
        }
    }

    /** @return 'ok'|'fail' */
    private function secretStatus(#[\SensitiveParameter] mixed $value): string
    {
        return is_string($value) && strlen($value) >= self::MINIMUM_SECRET_BYTES ? 'ok' : 'fail';
    }
}
