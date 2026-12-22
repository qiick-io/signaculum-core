<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Organisation;
use App\Rules\BrandingImageRule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Resolves organisation branding for login/consent when an org context is known.
 *
 * Context comes from the `organisation` UUID, then stays
 * in the session for the rest of the browser auth flow. Missing org fields fall
 * back to the instance Appearance settings.
 */
final class OrganisationBrandingService
{
    public const string SESSION_ID_KEY = 'organisation_branding_id';

    /**
     * @var array{logo: string, logo-dark: string}
     */
    public const BRANDING_ASSETS = [
        'logo' => 'logo_path',
        'logo-dark' => 'logo_dark_path',
    ];

    public function __construct(
        private readonly SettingsRepositoryService $settingsRepositoryService,
        private readonly ThemePresetService $themePresetService,
    ) {}

    /**
     * Capture the immutable organisation id for this browser auth flow.
     */
    public function captureFromRequest(Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $organisationId = $request->query('organisation');

        if (! is_string($organisationId) || ! Str::isUuid($organisationId)) {
            return;
        }

        if (Organisation::query()->whereKey($organisationId)->exists()) {
            $request->session()->put(self::SESSION_ID_KEY, $organisationId);
        }
    }

    /**
     * Organisation whose branding should overlay the instance theme, if any.
     */
    public function currentOrganisation(Request $request): ?Organisation
    {
        if (! $request->hasSession()) {
            return null;
        }

        $organisationId = $request->session()->get(self::SESSION_ID_KEY);

        if (! is_string($organisationId) || ! Str::isUuid($organisationId)) {
            return null;
        }

        return Organisation::query()->find($organisationId);
    }

    /**
     * Public URLs for the organisation logos (null when not uploaded).
     *
     * @return array{logoUrl: string|null, logoDarkUrl: string|null}
     */
    public function brandingUrls(Organisation $organisation): array
    {
        $url = function (string $asset) use ($organisation): ?string {
            $column = self::BRANDING_ASSETS[$asset] ?? null;

            if ($column === null) {
                return null;
            }

            $path = $organisation->{$column};

            if (! is_string($path) || BrandingImageRule::contentTypeForPath($path) === null) {
                return null;
            }

            return route('organisations.branding.show', [
                'organisation' => $organisation->getKey(),
                'asset' => $asset,
                'v' => pathinfo($path, PATHINFO_FILENAME),
            ]);
        };

        return [
            'logoUrl' => $url('logo'),
            'logoDarkUrl' => $url('logo-dark'),
        ];
    }

    /**
     * Instance appearance with organisation logo/colour overrides when present.
     *
     * @return array{
     *     themePreset: string,
     *     logoUrl: string|null,
     *     logoDarkUrl: string|null,
     *     faviconUrl: string|null,
     *     themeCss: array<string, mixed>,
     *     organisationSlug: string|null,
     *     organisationName: string|null
     * }
     */
    public function effectiveAppearance(Request $request): array
    {
        $instanceUrls = $this->settingsRepositoryService->brandingUrls();
        $organisation = $this->currentOrganisation($request);

        $theme = $this->organisationTheme($request, $organisation) ?? $this->themePresetService->current();

        $organisationUrls = $organisation instanceof Organisation
            ? $this->brandingUrls($organisation)
            : ['logoUrl' => null, 'logoDarkUrl' => null];

        return [
            'themePreset' => $theme['themePreset'],
            'logoUrl' => $organisationUrls['logoUrl'] ?? $instanceUrls['logoUrl'],
            'logoDarkUrl' => $organisationUrls['logoDarkUrl'] ?? $instanceUrls['logoDarkUrl'],
            'faviconUrl' => $instanceUrls['faviconUrl'],
            'themeCss' => array_intersect_key($theme, array_flip([
                'light',
                'dark',
                'brandPrimary',
                'brandPrimaryDark',
                'brandPrimaryForeground',
                'brandPrimaryDarkForeground',
            ])),
            'organisationSlug' => $organisation?->slug,
            'organisationName' => $organisation?->name,
        ];
    }

    /**
     * Theme with the organisation's brand colours, or null to keep the instance theme.
     *
     * The colours only apply where the organisation context belongs: the guest auth
     * screens (sign-in, two-factor, email code) and the consent screen. After sign-in
     * the account and admin areas keep the instance theme even though the id stays
     * in the session. A colour that fails WCAG AA (4.5:1 for button text, 3:1 for the
     * focus ring) is dropped in favour of the instance theme, so an organisation can
     * never make its own sign-in unreadable.
     *
     * @return array<string, mixed>|null
     */
    private function organisationTheme(Request $request, ?Organisation $organisation): ?array
    {
        $isBrandedAuthScreen = $request->user() === null
            || $request->routeIs('passport.authorizations.authorize');

        if (! $organisation instanceof Organisation || ! $isBrandedAuthScreen) {
            return null;
        }

        $brandColor = $organisation->brand_color;
        $brandColorDark = $organisation->brand_color_dark;
        $hasBrandColor = is_string($brandColor) && $brandColor !== '';
        $hasBrandColorDark = is_string($brandColorDark) && $brandColorDark !== '';

        if (! $hasBrandColor && ! $hasBrandColorDark) {
            return null;
        }

        $instanceTheme = $this->settingsRepositoryService->themeSettings();
        $theme = $this->themePresetService->resolve(
            $instanceTheme['theme_preset'],
            $hasBrandColor ? $brandColor : $instanceTheme['project_color'],
            $hasBrandColorDark ? $brandColorDark : $instanceTheme['project_color_dark'],
        );

        return $theme['brandPassesAa'] === true ? $theme : null;
    }

    /**
     * Absolute disk path for an organisation branding asset, or null when missing.
     */
    public function absolutePath(Organisation $organisation, string $asset): ?string
    {
        $column = self::BRANDING_ASSETS[$asset] ?? null;

        if ($column === null) {
            return null;
        }

        $path = $organisation->{$column};

        if (! is_string($path) || BrandingImageRule::contentTypeForPath($path) === null || ! Storage::disk('local')->exists($path)) {
            return null;
        }

        return $path;
    }
}
