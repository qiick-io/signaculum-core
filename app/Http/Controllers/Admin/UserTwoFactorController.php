<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\ResetUserTwoFactorAction;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\InertiaFlashToast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Admin → Users: reset two-factor authentication for an account.
 */
final class UserTwoFactorController extends Controller
{
    public function destroy(Request $request, User $user, ResetUserTwoFactorAction $resetUserTwoFactorAction): RedirectResponse
    {
        Gate::authorize('update', $user);

        $resetUserTwoFactorAction->execute($user);

        if ($request->user()?->getAuthIdentifier() === $user->getAuthIdentifier()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return to_route('login');
        }

        InertiaFlashToast::flash('success', __('Two-factor authentication was reset.'));

        return to_route('admin.users.index');
    }
}
