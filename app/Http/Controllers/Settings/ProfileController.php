<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\DeleteUserAction;
use App\Actions\RevokeOnPasswordChangeAction;
use App\Enums\WebhookEventEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\User;
use App\Notifications\AccountEmailChangedNotification;
use App\Services\Authorization\SuperAdminGuardService;
use App\Services\WebhookDispatcherService;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Account settings → Profile: show, update, and delete the signed-in user's profile.
 */
class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('settings/profile', [
            'mustVerifyEmail' => $user instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
            'timezones' => timezone_identifiers_list(),
            // Directory-linked accounts cannot self-delete (decision 2026-11-22).
            'canDeleteAccount' => $user instanceof User && ! $user->isLdapSourced(),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $previousEmail = $user->email;

        $user->fill($request->validated());
        $hasChangedEmail = $user->isDirty('email');

        if ($hasChangedEmail) {
            $user->email_verified_at = null;
        }

        $localeChanged = $user->isDirty('locale');
        $locale = $user->locale;
        $user->save();

        if ($hasChangedEmail) {
            app(RevokeOnPasswordChangeAction::class)->execute($user, $request->session()->getId());
            DB::afterCommit(function () use ($previousEmail, $user): void {
                rescue(fn () => Notification::route('mail', $previousEmail)
                    ->notify((new AccountEmailChangedNotification)->locale($user->preferredLocale() ?? app()->getLocale())));
                rescue(fn () => $user->sendEmailVerificationNotification());
            });
        }

        app(WebhookDispatcherService::class)->dispatch(WebhookEventEnum::UserUpdated, [
            'id' => $user->subject,
            'email' => $user->email,
            'name' => $user->name,
        ]);

        $redirect = to_route('profile.edit');

        if ($localeChanged && is_string($locale) && $locale !== '') {
            return $redirect->cookie('locale', $locale, 60 * 24 * 365);
        }

        return $redirect;
    }

    /**
     * Delete the user's profile.
     *
     * Deactivates (tokens / sessions / principal), revokes API keys, then erases the account
     * (DeleteUserAction), which sends `user.deleted` (the subject only) once it completes.
     */
    public function destroy(Request $request, DeleteUserAction $deleteUserAction): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->isLdapSourced()) {
            throw new HttpException(
                403,
                __('This account is managed by the identity directory. Ask a directory administrator to disable or remove it.'),
            );
        }

        if (app(SuperAdminGuardService::class)->isLastActiveSuperAdmin($user)) {
            throw ValidationException::withMessages([
                'password' => __('Cannot delete the last super-admin account.'),
            ]);
        }

        Auth::logout();

        // `user.deleted` is sent by the erasure when its case closes (ErasureOrchestratorService).
        $deleteUserAction->execute($user);

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
