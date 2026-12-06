<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Organisation;
use App\Services\OrganisationBrandingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Organisation settings view (name/slug, branding, and delete).
 */
final class OrganisationSettingsController extends Controller
{
    public function __invoke(
        Request $request,
        Organisation $organisation,
        OrganisationBrandingService $organisationBrandingService,
    ): Response {
        Gate::authorize('view', $organisation);

        $brandingUrls = $organisationBrandingService->brandingUrls($organisation);

        return Inertia::render('organisations/settings', [
            'organisation' => [
                'id' => $organisation->id,
                'name' => $organisation->name,
                'slug' => $organisation->slug,
                'is_mfa_required' => (bool) $organisation->is_mfa_required,
                'brand_color' => $organisation->brand_color,
                'brand_color_dark' => $organisation->brand_color_dark,
                'logo_url' => $brandingUrls['logoUrl'],
                'logo_dark_url' => $brandingUrls['logoDarkUrl'],
            ],
            'can' => [
                'update' => $request->user()?->can('update', $organisation) ?? false,
                'delete' => $request->user()?->can('delete', $organisation) ?? false,
            ],
            'view' => 'settings',
        ]);
    }
}
