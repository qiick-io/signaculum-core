<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\CreateUserAction;
use App\Actions\UpdateUserAction;
use App\Data\UserFilterData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Concerns\ValidatesSearchQueryTrait;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\User;
use App\Services\UserQueryService;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Qiick\Access\Passwords\PasswordPolicyService;
use Qiick\HttpBasics\Http\PaginationLinkHeaderBuilder;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin REST API: users list/show/create/update/deactivate/reset 2FA.
 */
final class UserController extends Controller
{
    use ValidatesSearchQueryTrait;

    /**
     * Query parameters the RFC 8288 `Link` header keeps, besides the page: the list's filters.
     * Anything else in the request (a token, a signature) is never echoed into the header.
     *
     * @var list<string>
     */
    private const array LIST_QUERY_PARAMETERS = ['search', 'status', 'sort', 'direction', 'per_page'];

    public function index(Request $request, UserQueryService $userQueryService): Response
    {
        Gate::authorize('viewAny', User::class);

        $perPage = min(
            max(1, (int) $request->integer('per_page', (int) config('api.default_per_page', 25))),
            (int) config('api.max_per_page', 100),
        );

        $filters = new UserFilterData(
            search: $this->validatedSearch($request),
            status: in_array($request->query('status'), ['active', 'deactivated'], true)
                ? (string) $request->query('status')
                : 'active',
            sort: in_array($request->query('sort'), UserQueryService::SORTABLE_COLUMNS, true)
                ? (string) $request->query('sort')
                : 'created_at',
            direction: $request->query('direction') === 'asc' ? 'asc' : 'desc',
            perPage: $perPage,
        );

        /** @var User $actor */
        $actor = $request->user();

        $users = $userQueryService->paginate($filters, $actor);

        return PaginationLinkHeaderBuilder::addTo(UserResource::collection($users)->response(), $users, config()->string('app.url'), self::LIST_QUERY_PARAMETERS);
    }

    public function show(User $user): UserResource
    {
        Gate::authorize('view', $user);

        return new UserResource($user);
    }

    public function store(Request $request, CreateUserAction $createUserAction): JsonResponse
    {
        Gate::authorize('create', User::class);

        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:'.User::NAME_PART_MAX_LENGTH],
            'last_name' => ['nullable', 'string', 'max:'.User::NAME_PART_MAX_LENGTH],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', app(PasswordPolicyService::class)->forAccount(User::passwordOwner($request->input('first_name'), $request->input('last_name'), $request->input('email')))],
            'timezone' => ['nullable', 'string', 'timezone:all'],
        ]);

        $user = $createUserAction->execute(
            $validated['first_name'],
            $validated['last_name'] ?? null,
            $validated['email'],
            $validated['password'],
        );

        if (isset($validated['timezone'])) {
            $user->forceFill(['timezone' => $validated['timezone']])->save();
        }

        // The database fills the defaults, such as the time zone.
        return (new UserResource($user->refresh()))
            ->response()
            ->setStatusCode(201);
    }

    public function update(Request $request, User $user, #[CurrentUser] User $actor, UpdateUserAction $updateUserAction): UserResource
    {
        Gate::authorize('update', $user);

        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:'.User::NAME_PART_MAX_LENGTH],
            'last_name' => ['nullable', 'string', 'max:'.User::NAME_PART_MAX_LENGTH],
            'email' => ['required', 'email', 'max:255', 'unique:users,email,'.$user->getKey()],
            'password' => ['nullable', 'string', app(PasswordPolicyService::class)->forAccount(User::passwordOwner($request->input('first_name'), $request->input('last_name'), $request->input('email'), $user->username))],
            'timezone' => ['nullable', 'string', 'timezone:all'],
        ]);

        $user = $updateUserAction->execute(
            $user,
            $validated['first_name'],
            $validated['last_name'] ?? null,
            $validated['email'],
            $validated['password'] ?? null,
            $validated['timezone'] ?? null,
            actor: $actor,
        );

        return new UserResource($user);
    }
}
