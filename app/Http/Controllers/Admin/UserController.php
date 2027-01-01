<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\CreateUserAction;
use App\Actions\UpdateUserAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListUsersRequest;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\UserQueryService;
use App\Support\InertiaFlashToast;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin users list with create/edit drawer. Activation, 2FA reset and instance-admin
 * toggles are separate controllers.
 */
final class UserController extends Controller
{
    /**
     * Lists users with search, active/deactivated filter, sort and pagination.
     */
    public function index(ListUsersRequest $request, UserQueryService $userQueryService): Response
    {
        $filters = $request->filters();
        /** @var User $actor */
        $actor = $request->user();
        $users = $userQueryService->paginateDirectory($filters, $actor);

        return Inertia::render('admin/users/index', [
            'users' => UserResource::collection($users),
            'canCreateUsers' => Gate::allows('create', User::class),
            'filters' => [
                'search' => $filters->search,
                'status' => $filters->status,
                'sort' => $filters->sort,
                'direction' => $filters->direction,
            ],
        ]);
    }

    /**
     * Creates a verified active user from the drawer.
     */
    public function store(StoreUserRequest $request, CreateUserAction $createUserAction): RedirectResponse
    {
        $createUserAction->execute(
            $request->string('first_name')->toString(),
            $request->filled('last_name') ? $request->string('last_name')->toString() : null,
            $request->string('email')->toString(),
            $request->string('password')->toString(),
            $request->filled('username') ? $request->string('username')->toString() : null,
        );

        InertiaFlashToast::flash('success', __('User created.'));

        return to_route('admin.users.index');
    }

    /**
     * Updates name, email and optional password from the drawer.
     */
    public function update(UpdateUserRequest $request, User $user, #[CurrentUser] User $actor, UpdateUserAction $updateUserAction): RedirectResponse
    {
        $updateUserAction->execute(
            $user,
            $request->string('first_name')->toString(),
            $request->filled('last_name') ? $request->string('last_name')->toString() : null,
            $request->string('email')->toString(),
            $request->filled('password') ? $request->string('password')->toString() : null,
            username: $request->input('username'),
            hasUsername: $request->exists('username'),
            actor: $actor,
        );

        InertiaFlashToast::flash('success', __('User updated.'));

        return to_route('admin.users.index');
    }
}
