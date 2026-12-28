<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\PermissionEnum;
use App\Models\Client;
use App\Models\User;
use App\Policies\SettingPolicy;
use App\Services\ImpersonationService;
use App\Services\OrganisationBrandingService;
use App\Services\SettingsRepositoryService;
use App\Services\UserNotificationsService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\Audit\Models\Activity;

/**
 * Shares Inertia props every page needs (auth user, branding, locale, flash)
 * so React layouts stay free of per-page bootstrap fetches.
 */
class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        // Whatever ended the session (logout, expiry, deactivation), the next page drops the key of the
        // encrypted browser history, so Back cannot restore a signed-in page.
        if ($request->user() === null) {
            Inertia::clearHistory();
        }

        $settings = app(SettingsRepositoryService::class);

        $appVersion = (string) config('app.version', 'dev');
        $buildRaw = config('app.build');
        $buildId = is_string($buildRaw) && $buildRaw !== ''
            ? substr($buildRaw, 0, 7)
            : null;

        return [
            ...parent::share($request),
            'name' => $settings->appName(),
            'locale' => app()->getLocale(),
            'availableLocales' => config('i18n.available_locales'),
            'instanceSettings' => ['reportBugUrl' => $settings->reportBugUrl()],
            // Shown under every new-password field (qiick/laravel-access policy guidance).
            'passwordGuidance' => fn (): string => $settings->passwordGuidance(),
            // The policy minimum behind that hint, for the strength meter's "meets the policy" line.
            'passwordMinLength' => fn (): int => $settings->passwordPolicy()->minLength(),
            'appVersion' => $appVersion,
            'appBuild' => $buildId === null ? null : [
                'id' => $buildId,
                'url' => 'https://github.com/qiick-io/signaculum-core/commit/'.$buildId,
            ],
            // Instance theme, with organisation logo/colour overrides when an org context is known.
            'projectAppearance' => fn (): array => app(OrganisationBrandingService::class)->effectiveAppearance($request),
            'auth' => (function () use ($request): array {
                $user = $request->user();
                $permissionResolver = app(EffectivePermissionResolver::class);

                return [
                    'user' => $user,
                    'permissions' => $user ? $permissionResolver->permissionsFor($user) : [],
                    'roleNames' => $user ? $permissionResolver->roleNamesFor($user) : [],
                    'isSuperAdmin' => $user ? $permissionResolver->isSuperAdmin($user) : false,
                    // Derived booleans keep existing nav props working; prefer useCan() in new UI.
                    'canManageSettings' => (bool) $user?->can(SettingPolicy::UPDATE_ABILITY),
                    'canManageUsers' => (bool) $user?->can('viewAny', User::class),
                    'canManageApplications' => (bool) $user?->can('viewAny', Client::class),
                    'canShowActivityLogs' => (bool) $user?->can('viewAny', Activity::class),
                    'canManageGroups' => $user ? $permissionResolver->hasPermission($user, PermissionEnum::CanShowGroups->value) : false,
                    'impersonation' => app(ImpersonationService::class)->sharedState($request),
                ];
            })(),
            // Bell unread badge: refreshed on every visit (no realtime required).
            'notifications' => fn (): array => [
                'unread_count' => $request->user() instanceof User
                    ? app(UserNotificationsService::class)->unreadCount($request->user())
                    : 0,
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
