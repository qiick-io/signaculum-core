<?php

declare(strict_types=1);

namespace App\Http\Controllers\Oidc;

use App\Services\AccessTokenKeyService;
use App\Services\SigningKeyService;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * `GET /.well-known/jwks.json`: public keys that verify id_token and logout_token
 * signatures, and the Passport key that verifies RFC 9068 access tokens.
 *
 * The rotation lead time lets cached key sets expire before staged keys sign.
 */
final class JwksController
{
    public function __invoke(SigningKeyService $signingKeyService, AccessTokenKeyService $accessTokenKeyService): JsonResponse
    {
        // Access-token key last, under its own kid (RFC 9068 §4); discovery's id_token
        // algorithms keep reading the signing keys alone.
        $keySet = $signingKeyService->publicKeySet();

        // A missing or broken Passport key must not take down id_token verification:
        // the fault is reported, and the id_token signing keys are still served.
        try {
            $keySet['keys'][] = $accessTokenKeyService->publicJwk();
        } catch (Throwable $exception) {
            report($exception);
        }

        return response()
            ->json($keySet, options: JSON_UNESCAPED_SLASHES)
            ->header('Content-Type', 'application/jwk-set+json')
            ->header('Cache-Control', 'public, max-age='.SigningKeyService::JWKS_CACHE_SECONDS);
    }
}
