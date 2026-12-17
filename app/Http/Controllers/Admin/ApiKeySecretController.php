<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\RotateApiKeyAction;
use App\Enums\ApiKeyManagementAreaEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateApiKeySecretRequest;
use App\Models\ApiKey;
use App\Models\User;
use App\Support\InertiaFlashToast;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/**
 * Rotates an API key's secret (shown once) with a new bounded expiry; the old secret keeps
 * working for the grace window.
 */
final class ApiKeySecretController extends Controller
{
    public function update(UpdateApiKeySecretRequest $request, ApiKey $apiKey, RotateApiKeyAction $rotateApiKeyAction): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $issuedApiKey = $rotateApiKeyAction->execute($apiKey, $user, $request->expiresAt());

        Inertia::flash([
            'plain_text_api_key' => $issuedApiKey->plainTextToken,
            'issued_api_key' => [
                'name' => $issuedApiKey->apiKey->name,
                'reason' => 'rotated',
                'previous_secret_valid_until' => $issuedApiKey->apiKey->previous_key_valid_until?->toIso8601String(),
            ],
            'toast' => InertiaFlashToast::payload('success', __('API key rotated.')),
        ]);

        return to_route(
            ApiKeyManagementAreaEnum::forOrganisation($apiKey->organisation_id)->value,
            ApiKeyManagementAreaEnum::perimeterQuery($apiKey->organisation_id),
        );
    }
}
