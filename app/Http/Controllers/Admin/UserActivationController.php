<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\DeactivateUserAction;
use App\Actions\ReactivateUserAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateUserActivationRequest;
use App\Models\User;
use App\Support\InertiaFlashToast;
use Illuminate\Http\RedirectResponse;

/**
 * Admin → Users: activate or deactivate an account (tokens + back-channel on deactivate).
 */
final class UserActivationController extends Controller
{
    public function update(
        UpdateUserActivationRequest $request,
        User $user,
        DeactivateUserAction $deactivateUserAction,
        ReactivateUserAction $reactivateUserAction,
    ): RedirectResponse {
        if ($request->shouldActivate()) {
            $reactivateUserAction->execute($user);
            InertiaFlashToast::flash('success', __('User reactivated.'));
        } else {
            $deactivateUserAction->execute($user, $request->user());
            InertiaFlashToast::flash('success', __('User deactivated.'));
        }

        return to_route('admin.users.index');
    }
}
