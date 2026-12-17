<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Support\InertiaFlashToast;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\PermissionRegistrar;

/**
 * Instance → Performance: runtime and bootstrap cache status plus the permission-cache flush.
 * Routes require `can-manage-settings` (same gate as the other instance settings pages).
 */
final class PerformanceSettingsController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('settings/performance', [
            'status' => [
                'cacheStore' => (string) config('cache.default'),
                'queueConnection' => (string) config('queue.default'),
                'appEnv' => app()->environment(),
                'appDebug' => (bool) config('app.debug'),
            ],
            'bootstrap' => $this->bootstrapCacheStatus(),
        ]);
    }

    /**
     * Clears Spatie's role and permission cache.
     */
    public function flushSpatiePermissions(PermissionRegistrar $permissionRegistrar): RedirectResponse
    {
        $permissionRegistrar->forgetCachedPermissions();

        InertiaFlashToast::flash('success', __('Permission cache flushed.'));

        return to_route('settings.performance.edit');
    }

    /**
     * @return array{configCached: bool, routesCached: bool, eventsCached: bool, packagesCached: bool}
     */
    private function bootstrapCacheStatus(): array
    {
        return [
            'configCached' => app()->configurationIsCached(),
            'routesCached' => app()->routesAreCached(),
            'eventsCached' => app()->eventsAreCached(),
            'packagesCached' => is_file(app()->getCachedPackagesPath()),
        ];
    }
}
