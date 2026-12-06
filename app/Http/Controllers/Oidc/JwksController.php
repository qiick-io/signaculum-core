<?php

declare(strict_types=1);

namespace App\Http\Controllers\Oidc;

use App\Services\SigningKeyService;
use Illuminate\Http\JsonResponse;

/**
 * `GET /.well-known/jwks.json`: public keys that verify id_token signatures.
 *
 * The rotation lead time lets cached key sets expire before staged keys sign.
 */
final class JwksController
{
    public function __invoke(SigningKeyService $signingKeyService): JsonResponse
    {
        return response()
            ->json($signingKeyService->publicKeySet(), options: JSON_UNESCAPED_SLASHES)
            ->header('Content-Type', 'application/jwk-set+json')
            ->header('Cache-Control', 'public, max-age='.SigningKeyService::JWKS_CACHE_SECONDS);
    }
}
