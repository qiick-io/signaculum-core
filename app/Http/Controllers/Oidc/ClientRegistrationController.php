<?php

declare(strict_types=1);

namespace App\Http\Controllers\Oidc;

use App\Actions\CreateApplicationAction;
use App\Http\Requests\Oidc\RegisterClientRequest;
use App\Policies\DynamicClientRegistrationPolicy;
use Illuminate\Http\JsonResponse;

/**
 * RFC 7591 §3.2.1 returns registered metadata and a confidential client's one-time secret.
 */
final class ClientRegistrationController
{
    public function __invoke(RegisterClientRequest $request, CreateApplicationAction $createApplication, DynamicClientRegistrationPolicy $policy): JsonResponse
    {
        $scopes = $request->scopes();
        $client = $createApplication->execute($request->toData(), $request->grantTypes(), $scopes, $policy->initialAccessTokenId());

        return response()->json([
            'client_id' => $client->getKey(),
            'client_id_issued_at' => $client->created_at?->getTimestamp(),
            'client_name' => $client->name,
            'redirect_uris' => $client->redirect_uris,
            'token_endpoint_auth_method' => $request->authenticationMethod(),
            'grant_types' => $client->grant_types,
            'response_types' => ['code'],
            ...($scopes === null ? [] : ['scope' => implode(' ', $scopes)]),
            ...(is_string($client->plainSecret) ? ['client_secret' => $client->plainSecret, 'client_secret_expires_at' => 0] : []),
        ], 201)->header('Cache-Control', 'no-store')->header('Pragma', 'no-cache');
    }
}
