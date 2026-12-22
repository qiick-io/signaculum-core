<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Rules\BrandingImageRule;
use App\Services\BrandingStorageService;
use App\Services\SettingsRepositoryService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves the uploaded logo, dark logo and favicon (Settings → Appearance). Public: the login
 * page and the favicon need them before sign-in. The URL carries the file name, so browsers
 * may cache it for a long time. Uploads are limited to images by UpdateAppearanceSettingsRequest.
 */
final class BrandingController extends Controller
{
    public function show(string $asset, SettingsRepositoryService $settings, BrandingStorageService $brandingStorage): StreamedResponse
    {
        abort_unless(array_key_exists($asset, SettingsRepositoryService::BRANDING_ASSETS), 404);

        $path = $settings->all()[SettingsRepositoryService::BRANDING_ASSETS[$asset]] ?? null;

        $contentType = BrandingImageRule::contentTypeForPath(is_string($path) ? $path : null);

        abort_unless(is_string($path) && $contentType !== null, 404);
        $disk = $brandingStorage->diskFor($path);
        abort_if($disk === null, 404);

        return $disk->response($path, null, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
        ]);
    }
}
