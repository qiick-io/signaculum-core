<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PreviewApiKeyAccessRequest;
use App\Models\User;
use App\Services\ApiKeyEffectiveAccessService;
use Illuminate\Http\JsonResponse;

/** Return the preview for a permitted API key selection without changing the principal. */
final class PreviewApiKeyAccessController extends Controller
{
    public function __invoke(PreviewApiKeyAccessRequest $request, ApiKeyEffectiveAccessService $effectiveAccess): JsonResponse
    {
        /** @var User $issuer */
        $issuer = $request->user();
        /** @var list<string> $scopes */
        $scopes = $request->validated('scopes', []);

        return response()->json(
            $effectiveAccess->preview($issuer, $scopes, $request->validated('organisation_id')),
            headers: ['Cache-Control' => 'private, no-store'],
        );
    }
}
