<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\UpdateOrganisationBrandingAction;
use App\Http\Requests\Organisations\UpdateOrganisationBrandingRequest;
use App\Models\Organisation;
use App\Rules\BrandingImageRule;
use App\Services\BrandingStorageService;
use App\Services\OrganisationBrandingService;
use App\Support\InertiaFlashToast;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Per-organisation branding: public asset serve and settings update.
 */
final class OrganisationBrandingController extends Controller
{
    /**
     * Public logo for login/consent (same cache headers as instance branding).
     */
    public function show(
        Organisation $organisation,
        string $asset,
        OrganisationBrandingService $organisationBrandingService,
        BrandingStorageService $brandingStorage,
    ): StreamedResponse {
        abort_unless(array_key_exists($asset, OrganisationBrandingService::BRANDING_ASSETS), 404);

        $path = $organisationBrandingService->absolutePath($organisation, $asset);

        $contentType = BrandingImageRule::contentTypeForPath($path);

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

    public function update(
        UpdateOrganisationBrandingRequest $request,
        Organisation $organisation,
        UpdateOrganisationBrandingAction $updateOrganisationBrandingAction,
    ): RedirectResponse {
        $updateOrganisationBrandingAction->execute(
            $organisation,
            $request->colours(),
            $request->uploads(),
            $request->removals(),
        );

        InertiaFlashToast::flash('success', __('Organisation branding saved.'));

        return to_route('organisations.settings', $organisation);
    }
}
