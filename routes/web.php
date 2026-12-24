<?php

declare(strict_types=1);

use App\Http\Controllers\AcceptInvitationController;
use App\Http\Controllers\Auth\EmailLoginCodeController;
use App\Http\Controllers\Auth\SetupController;
use App\Http\Controllers\BrandingController;
use App\Http\Controllers\CommandPaletteSearchController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\Oidc\EndSessionController;
use App\Http\Controllers\OrganisationBrandingController;
use App\Http\Controllers\OrganisationController;
use App\Http\Controllers\OrganisationInvitationController;
use App\Http\Controllers\OrganisationMemberController;
use App\Http\Controllers\OrganisationMemberOptionsController;
use App\Http\Controllers\OrganisationSettingsController;
use App\Http\Controllers\StopImpersonationController;
use App\Http\Middleware\RedirectEmailCodeDuringOrganisationStepUpMiddleware;
use App\Services\OrganisationBrandingService;
use App\Services\SettingsRepositoryService;
use Illuminate\Support\Facades\Route;

/*
 * Signaculum has no public landing page: the root sends people to their account.
 */
Route::redirect('/', '/dashboard')->name('home');

Route::get('setup', [SetupController::class, 'show'])->name('setup.show');

Route::prefix('setup')->name('setup.')->middleware('throttle:first-run-setup')->group(function (): void {
    Route::post('validate', [SetupController::class, 'validateLink'])->name('validate');
    Route::post('/', [SetupController::class, 'store'])->name('store');
});

Route::middleware(['guest', RedirectEmailCodeDuringOrganisationStepUpMiddleware::class])->group(function (): void {
    Route::get('login/email-code', [EmailLoginCodeController::class, 'create'])
        ->name('login.email-code.show');
    Route::post('login/email-code', [EmailLoginCodeController::class, 'store'])
        ->middleware('throttle:email-login-code')
        ->name('login.email-code.store');
    Route::post('login/email-code/verify', [EmailLoginCodeController::class, 'verify'])
        ->middleware('throttle:email-login-code')
        ->name('login.email-code.verify');
});

// Uploaded logo and favicon (Settings → Appearance): public, the login page needs them.
Route::get('branding/{asset}', [BrandingController::class, 'show'])
    ->whereIn('asset', array_keys(SettingsRepositoryService::BRANDING_ASSETS))
    ->name('branding.show');

// Per-organisation logos for login/consent when an org context is known (#67).
Route::get('organisations/{organisation}/branding/{asset}', [OrganisationBrandingController::class, 'show'])
    ->whereUuid('organisation')
    ->whereIn('asset', array_keys(OrganisationBrandingService::BRANDING_ASSETS))
    ->name('organisations.branding.show');

/*
 * RP-initiated logout (OIDC RP-Initiated Logout 1.0). Web middleware: needs the
 * browser session. CSRF is exempt for the endpoint itself so RPs can POST.
 */
Route::match(['get', 'post'], 'oauth/end-session', EndSessionController::class)
    ->middleware('throttle:oidc-end-session')
    ->name('oidc.end-session');
Route::post('oauth/end-session/confirm', [EndSessionController::class, 'confirm'])
    ->middleware('throttle:oidc-end-session')
    ->name('oidc.end-session.confirm');

Route::get('invitations/{token}', [AcceptInvitationController::class, 'show'])
    ->middleware('throttle:organisation-invitations')
    ->name('invitations.accept');
Route::post('invitations/{token}', [AcceptInvitationController::class, 'store'])
    ->middleware(['auth', 'verified', 'throttle:organisation-invitations'])
    ->name('invitations.accept.store');

Route::middleware(['auth', 'verified'])->whereUuid('organisation')->group(function () {
    Route::get('search', CommandPaletteSearchController::class)
        ->middleware('throttle:60,1')
        ->name('search');

    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount'])->name('notifications.unread-count');
    Route::post('notifications/read', [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::post('notifications/unread', [NotificationController::class, 'markUnread'])->name('notifications.unread');

    Route::get('dashboard', DashboardController::class)->name('dashboard');

    Route::delete('impersonation', StopImpersonationController::class)->name('impersonation.destroy');

    Route::get('organisations', [OrganisationController::class, 'index'])->name('organisations.index');
    Route::post('organisations', [OrganisationController::class, 'store'])
        ->middleware('throttle:organisation-creations')
        ->name('organisations.store');
    Route::get('organisations/{organisation}', [OrganisationController::class, 'show'])->name('organisations.show');
    Route::put('organisations/{organisation}', [OrganisationController::class, 'update'])->name('organisations.update');
    Route::delete('organisations/{organisation}', [OrganisationController::class, 'destroy'])->name('organisations.destroy');

    Route::get('organisations/{organisation}/invitations', [OrganisationInvitationController::class, 'index'])
        ->name('organisations.invitations.index');
    Route::post('organisations/{organisation}/invitations', [OrganisationInvitationController::class, 'store'])
        ->middleware('throttle:organisation-invitations')
        ->name('organisations.invitations.store');
    Route::put('organisations/{organisation}/invitations/{invitation}', [OrganisationInvitationController::class, 'update'])
        ->whereNumber('invitation')
        ->middleware('throttle:organisation-invitations')
        ->name('organisations.invitations.update');
    Route::delete('organisations/{organisation}/invitations/{invitation}', [OrganisationInvitationController::class, 'destroy'])
        ->whereNumber('invitation')
        ->name('organisations.invitations.destroy');

    Route::get('organisations/{organisation}/settings', OrganisationSettingsController::class)
        ->name('organisations.settings');
    Route::put('organisations/{organisation}/branding', [OrganisationBrandingController::class, 'update'])
        ->name('organisations.branding.update');

    Route::get('organisations/{organisation}/member-options', OrganisationMemberOptionsController::class)
        ->name('organisations.member-options');
    Route::post('organisations/{organisation}/members', [OrganisationMemberController::class, 'store'])
        ->name('organisations.members.store');
    Route::put('organisations/{organisation}/members/{user}', [OrganisationMemberController::class, 'update'])
        ->whereNumber('user')
        ->name('organisations.members.update');
    Route::delete('organisations/{organisation}/members/{user}', [OrganisationMemberController::class, 'destroy'])
        ->whereNumber('user')
        ->name('organisations.members.destroy');
});

require __DIR__.'/admin.php';
require __DIR__.'/settings.php';
