<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\StartUserImpersonationAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StartUserImpersonationRequest;
use App\Models\User;
use App\Support\InertiaFlashToast;
use Illuminate\Http\RedirectResponse;

/**
 * Admin → Users: begin impersonating a non-admin account.
 */
final class UserImpersonationController extends Controller
{
    public function store(
        StartUserImpersonationRequest $request,
        User $user,
        StartUserImpersonationAction $startUserImpersonationAction,
    ): RedirectResponse {
        $actor = $request->user();
        assert($actor instanceof User);

        $startUserImpersonationAction->execute($request, $actor, $user);

        InertiaFlashToast::flash('success', __('Now viewing as :name.', ['name' => $user->name]));

        return to_route('dashboard');
    }
}
