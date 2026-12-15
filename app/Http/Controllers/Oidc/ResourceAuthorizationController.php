<?php

declare(strict_types=1);

namespace App\Http\Controllers\Oidc;

use App\Oidc\OidcAccessToken;
use App\Services\ResourceIndicatorService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Date;
use Laravel\Passport\Client;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use Laravel\Passport\Passport;
use Laravel\Passport\Scope;

/** RFC 8707 §2.1: consent for a client covers only the audience the user approved. */
final class ResourceAuthorizationController extends AuthorizationController
{
    /** @param Scope[] $scopes */
    protected function hasGrantedScopes(Authenticatable $user, Client $client, array $scopes): bool
    {
        $resource = request()->attributes->get(ResourceIndicatorService::AUTHORIZATION_ATTRIBUTE);
        $resources = app(ResourceIndicatorService::class)->query(ResourceIndicatorService::ACCESS_TOKENS)
            ->select('passport_id')
            ->whereColumn('passport_id', Passport::token()->qualifyColumn('id'));
        $activeTokens = $client->tokens()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('revoked', false)
            ->where('expires_at', '>', Date::now());

        if (is_string($resource) && $resource !== OidcAccessToken::defaultAudience()) {
            $activeTokens->whereExists($resources->where('resource', $resource));
        } else {
            // Previous userinfo grants have no resource metadata.
            $activeTokens->whereNotExists($resources->where('resource', '<>', OidcAccessToken::defaultAudience()));
        }

        return $scopes === []
            ? $activeTokens->exists()
            : collect($scopes)->pluck('id')->diff($activeTokens->pluck('scopes')->flatten())->isEmpty();
    }
}
