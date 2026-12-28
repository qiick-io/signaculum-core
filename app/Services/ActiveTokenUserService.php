<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * Reads the live account state before user tokens are issued or a consent is stored. The
 * row lock is the one DeactivateUserAction takes first, so a deactivation either commits
 * first and the write is refused, or waits until the write is done and then revokes it.
 *
 * Lock order: the account row, then the token family root, then the tokens.
 */
final class ActiveTokenUserService
{
    public function __construct(private readonly OidcSessionService $oidcSessions) {}

    /**
     * Call inside the transaction that writes the tokens, so the lock lasts until they exist.
     *
     * @throws OAuthServerException `invalid_grant` when the account is missing or inactive
     */
    public function lockActive(int|string|null $userIdentifier): User
    {
        $user = $this->lockUser($userIdentifier);

        if ($user === null || ! $user->is_active) {
            throw OAuthServerException::invalidGrant('The account is inactive');
        }

        return $user;
    }

    /**
     * Call inside the transaction that stores a consent. A request that loaded the browser
     * identity before a deactivation still carries a `sid` the deactivation ended, also once
     * the account is active again.
     *
     * @throws OAuthServerException `access_denied` when the account or its browser session is no longer active
     */
    public function lockActiveApprover(int|string|null $userIdentifier): void
    {
        $user = $this->lockUser($userIdentifier);

        if ($user === null || ! $user->is_active || ! $this->oidcSessions->isCurrentSessionLive($user)) {
            throw OAuthServerException::accessDenied('The account or its session is no longer active');
        }
    }

    private function lockUser(int|string|null $userIdentifier): ?User
    {
        return $userIdentifier === null
            ? null
            : User::query()->whereKey($userIdentifier)->lockForUpdate()->first();
    }
}
