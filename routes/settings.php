<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Http\Controllers\Admin\ApiKeyController;
use App\Http\Controllers\Settings\AccountExportController;
use App\Http\Controllers\Settings\AppearanceSettingsController;
use App\Http\Controllers\Settings\BrowserSessionController;
use App\Http\Controllers\Settings\ConfirmFactorRecoveryController;
use App\Http\Controllers\Settings\ConnectedApplicationController;
use App\Http\Controllers\Settings\InstanceEmailTemplatesController;
use App\Http\Controllers\Settings\InstanceLocalizationSettingsController;
use App\Http\Controllers\Settings\InstanceSecuritySettingsController;
use App\Http\Controllers\Settings\InstanceSettingsController;
use App\Http\Controllers\Settings\LocaleController;
use App\Http\Controllers\Settings\PerformanceSettingsController;
use App\Http\Controllers\Settings\PermissionsSettingsController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\RecoveryCodesController;
use App\Http\Controllers\Settings\RolesSettingsController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Settings\SettingsPlaceholderController;
use App\Http\Controllers\Settings\SidebarSettingsController;
use App\Http\Controllers\Settings\WebhookController;
use App\Policies\SettingPolicy;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;

// The passkeys package binds the bigint key on its own route.
app()->booted(static function (): void {
    $routes = Route::getRoutes();
    $routes->refreshNameLookups();
    $routes->getByName('passkey.destroy')?->whereNumber('passkey');
});

Route::middleware(['auth'])->group(function () {
    Route::post('user/step-up/recover-factor', ConfirmFactorRecoveryController::class)->name('access.step-up.recover-factor');

    if (! Features::canManageTwoFactorAuthentication() && Features::canManagePasskeys()) {
        Route::get('user/two-factor-recovery-codes', [RecoveryCodesController::class, 'index'])->name('two-factor.recovery-codes');
        Route::post('user/two-factor-recovery-codes', [RecoveryCodesController::class, 'store'])->name('two-factor.regenerate-recovery-codes');
    }

    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::get('settings/profile/export', AccountExportController::class)
        ->middleware('throttle:account-export')
        ->name('profile.export');

    Route::patch('settings/locale', [LocaleController::class, 'update'])->name('locale.update');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('settings/api-keys', [ApiKeyController::class, 'settingsIndex'])
        ->middleware('permission:'.PermissionEnum::CanShowApiKeys->value)
        ->name('settings.api-keys.index');

    Route::get('settings/organisations/api-keys', [ApiKeyController::class, 'organisationIndex'])
        ->middleware('permission:'.PermissionEnum::CanShowApiKeys->value)
        ->name('settings.organisation-api-keys.index');

    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::get('settings/sessions', [BrowserSessionController::class, 'index'])
        ->middleware(RequirePassword::class)
        ->name('sessions.index');
    Route::delete('settings/sessions/others', [BrowserSessionController::class, 'destroyOthers'])
        ->middleware(RequirePassword::class)
        ->name('sessions.destroy-others');
    Route::delete('settings/sessions/{publicId}', [BrowserSessionController::class, 'destroy'])
        ->where('publicId', '[0-9a-f]{64}')
        ->middleware(RequirePassword::class)
        ->name('sessions.destroy');

    Route::get('settings/connected-apps', [ConnectedApplicationController::class, 'index'])->name('connected-applications.index');
    Route::get('settings/connected-applications', function () {
        return redirect()->route('connected-applications.index');
    });
    Route::delete('settings/connected-apps/{clientId}', [ConnectedApplicationController::class, 'destroy'])->whereUuid('clientId')->name('connected-applications.destroy');
    Route::delete('settings/connected-applications/{clientId}', [ConnectedApplicationController::class, 'destroy'])->whereUuid('clientId');

    // Instance settings, as Excubia's project settings, for instance admins (SettingPolicy).
    // `can` runs after route-model binding; `permission` checks the same permission before it,
    // so a missing webhook answers 403 like an existing one.
    Route::middleware(['permission:'.PermissionEnum::CanManageSettings->value, 'can:'.SettingPolicy::UPDATE_ABILITY])->group(function () {
        Route::get('settings/general', [InstanceSettingsController::class, 'edit'])->name('instance.edit');
        Route::put('settings/general', [InstanceSettingsController::class, 'update'])->name('instance.update');
        Route::redirect('settings/instance', '/settings/general');

        Route::get('settings/localization', [InstanceLocalizationSettingsController::class, 'edit'])->name('instance.localization.edit');
        Route::put('settings/localization', [InstanceLocalizationSettingsController::class, 'update'])->name('instance.localization.update');
        Route::redirect('settings/instance/localization', '/settings/localization');

        Route::get('settings/authentication-security', [InstanceSecuritySettingsController::class, 'edit'])
            ->middleware(RequirePassword::class)
            ->name('instance.security.edit');
        Route::put('settings/authentication-security', [InstanceSecuritySettingsController::class, 'update'])
            ->middleware(RequirePassword::class)
            ->name('instance.security.update');
        Route::redirect('settings/instance/security', '/settings/authentication-security');

        Route::get('settings/mail', [InstanceEmailTemplatesController::class, 'edit'])->name('settings.mail.edit');
        Route::put('settings/mail', [InstanceEmailTemplatesController::class, 'update'])->name('settings.mail.update');
        Route::get('settings/instance/email-templates', function () {
            return redirect()->route('settings.mail.edit');
        })->name('instance.email-templates.edit');
        Route::put('settings/instance/email-templates', [InstanceEmailTemplatesController::class, 'update'])
            ->name('instance.email-templates.update');

        Route::get('settings/integrations', [WebhookController::class, 'index'])->name('instance.webhooks.index');
        Route::post('settings/integrations', [WebhookController::class, 'store'])->name('instance.webhooks.store');
        Route::put('settings/integrations/private-urls', [WebhookController::class, 'updatePrivateUrlsSetting'])->name('instance.webhooks.private-urls.update');
        Route::put('settings/integrations/{webhook}', [WebhookController::class, 'update'])->whereUuid('webhook')->name('instance.webhooks.update');
        Route::delete('settings/integrations/{webhook}', [WebhookController::class, 'destroy'])->whereUuid('webhook')->name('instance.webhooks.destroy');
        Route::redirect('settings/instance/webhooks', '/settings/integrations');

        Route::get('settings/appearance', [AppearanceSettingsController::class, 'edit'])->name('appearance.edit');
        Route::put('settings/appearance', [AppearanceSettingsController::class, 'update'])->name('appearance.update');

        Route::get('settings/sidebar', [SidebarSettingsController::class, 'edit'])->name('settings.sidebar.edit');

        Route::get('settings/performance', [PerformanceSettingsController::class, 'edit'])->name('settings.performance.edit');
        Route::post('settings/performance/flush-permissions', [PerformanceSettingsController::class, 'flushSpatiePermissions'])
            ->name('settings.performance.flush-permissions');

        Route::get('settings/roles', [RolesSettingsController::class, 'index'])->name('settings.roles.index');
        Route::get('settings/permissions', [PermissionsSettingsController::class, 'index'])->name('settings.permissions.index');

        Route::get('settings/{settingsPage}', SettingsPlaceholderController::class)
            ->whereIn('settingsPage', ['jobs', 'system'])
            ->name('settings.placeholder');
    });
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
