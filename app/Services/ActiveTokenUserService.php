<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use League\OAuth2\Server\Exception\OAuthServerException;

/**
 * Reads the live account state before a grant issues user tokens. The row lock is the one
 * DeactivateUserAction takes, so a deactivation either commits first and the grant is
 * refused, or waits until the tokens exist and then revokes them.
 */
final class ActiveTokenUserService
{
    /**
     * Call inside the transaction that writes the tokens, so the lock lasts until they exist.
     *
     * @throws OAuthServerException `invalid_grant` when the account is missing or inactive
     */
    public function lockActive(int|string|null $userIdentifier): User
    {
        $user = $userIdentifier === null
            ? null
            : User::query()->whereKey($userIdentifier)->lockForUpdate()->first();

        if ($user === null || ! $user->is_active) {
            throw OAuthServerException::invalidGrant('The account is inactive');
        }

        return $user;
    }
}
