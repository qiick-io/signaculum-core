<?php

declare(strict_types=1);

namespace App\Policies;

use SensitiveParameter;

/**
 * An operator must enable RFC 7591 registration and provision an initial access token.
 * The deployment stores only its SHA-256 digest.
 */
final class DynamicClientRegistrationPolicy
{
    public const int ATTEMPTS_PER_MINUTE = 10;

    public function isEnabled(): bool
    {
        return config()->boolean('oidc.registration.enabled')
            && preg_match('/\A[0-9a-f]{64}\z/', config()->string('oidc.registration.initial_access_token_hash')) === 1;
    }

    /** Identify the bootstrap credential without writing the bearer token or its configured digest. */
    public function initialAccessTokenId(): string
    {
        return hash('sha256', 'signaculum-dcr:'.config()->string('oidc.registration.initial_access_token_hash'));
    }

    public function canRegister(#[SensitiveParameter] ?string $token): bool
    {
        return $this->isEnabled()
            && $token !== null
            && $token !== ''
            && hash_equals(config()->string('oidc.registration.initial_access_token_hash'), hash('sha256', $token));
    }
}
