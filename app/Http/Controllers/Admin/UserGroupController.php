<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\InstanceAdminDemotionReasonEnum;
use App\Enums\RoleEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreUserGroupRequest;
use App\Http\Requests\Admin\UpdateUserGroupRequest;
use App\Http\Requests\Concerns\ValidatesListPerPageTrait;
use App\Http\Requests\Concerns\ValidatesSearchQueryTrait;
use App\Http\Resources\UserGroupResource;
use App\Models\OrganisationMembership;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Access\OrganisationPerimeterService;
use App\Services\Access\PlatformTeamResolverService;
use App\Services\Authorization\SuperAdminGuardService;
use App\Services\InstanceAdminDemotionService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Qiick\Access\Resources\ResourceRoleWriteContextService;

/**
 * Admin list, create, edit and soft-delete for user groups and their memberships.
 *
 * An edit or deletion can take the admin role away from the group's members, so both run
 * through {@see InstanceAdminDemotionService} (`group_changed`).
 */
class UserGroupController extends Controller
{
    use ValidatesListPerPageTrait;
    use ValidatesSearchQueryTrait;

    public function index(Request $request, OrganisationPerimeterService $perimeter): Response|JsonResponse
    {
        abort_unless(Gate::allows('viewAny', UserGroup::class), 403);

        $search = $this->validatedSearch($request);
        $sort = match ($request->string('sort')->toString()) {
            'created_at' => 'created_at',
            'updated_at' => 'updated_at',
            default => 'name',
        };
        $direction = strtolower($request->string('direction')->toString()) === 'desc' ? 'desc' : 'asc';
        $wantsJson = $request->expectsJson();

        $query = UserGroup::query()->withCount(['users', 'roles']);
        /** @var User $actor */
        $actor = $request->user();

        if (! $perimeter->hasInstanceAccess($actor)) {
            $query->whereIn('organisation_id', $perimeter->organisations($actor, 'manage')->select('organisations.id'));
        }

        if (! $wantsJson) {
            $query->with([
                'roles:id,name',
                'users:id,first_name,last_name,email',
            ]);
        }

        if ($request->boolean('trashed')) {
            $query->onlyTrashed();
        }

        if (filled($search)) {
            $like = $query->getModel()->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $query->where(function ($builder) use ($search, $like): void {
                $builder->where('name', $like, "%{$search}%")
                    ->orWhere('description', $like, "%{$search}%");
            });
        }

        $paginator = $query
            ->orderBy($sort, $direction)
            ->paginate($this->validatedListPerPage($request))
            ->withQueryString();

        if ($wantsJson) {
            return UserGroupResource::collection($paginator)->response($request);
        }

        $paginator->setCollection(
            $paginator->getCollection()->map(
                fn (UserGroup $group): array => (new UserGroupResource($group))->toArray($request)
            )
        );

        return Inertia::render('admin/groups/index', [
            'groups' => $paginator,
            'hasInstanceAccess' => $perimeter->hasInstanceAccess($actor),
            'organisations' => $perimeter->organisations($actor, 'manage')->orderBy('name')->get(['id', 'name']),
            'filters' => [
                'search' => $search,
                'trashed' => $request->boolean('trashed'),
                'sort' => $sort,
                'direction' => $direction,
            ],
            'roles' => Role::query()->where('is_assignable', true)->orderBy('name')->get(['id', 'name']),
            'users' => $perimeter->visibleUsers($actor, 'manage')
                ->where('is_active', true)
                ->orderBy('first_name')
                ->orderBy('last_name')
                ->get(['id', 'first_name', 'last_name', 'email'])
                ->map(static fn (User $user): array => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                ])
                ->values()
                ->all(),
        ]);
    }

    public function store(StoreUserGroupRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $organisationId = $request->organisationBoundary();

        app(SuperAdminGuardService::class)->guardRoleWrite(
            app(SuperAdminGuardService::class)->usersByIds($validated['user_ids'] ?? []),
            function () use ($validated, $organisationId): void {
                $this->verifyAssignments($organisationId, $validated['user_ids'] ?? [], $validated['role_ids'] ?? []);
                $group = new UserGroup([
                    'name' => $validated['name'],
                    'description' => $validated['description'] ?? null,
                ]);

                $group->forceFill(['organisation_id' => $organisationId, 'is_instance' => $organisationId === null])->save();

                app(ResourceRoleWriteContextService::class)->run($group, function () use ($group, $validated): void {
                    $group->users()->sync($validated['user_ids'] ?? []);
                    $group->roles()->sync($validated['role_ids'] ?? []);
                });
            },
            $request->user(),
            'role_ids',
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group created.')]);

        return to_route('admin.groups.index');
    }

    public function update(UpdateUserGroupRequest $request, UserGroup $group): RedirectResponse
    {
        $validated = $request->validated();
        $guard = app(SuperAdminGuardService::class);

        $nextUserIds = array_key_exists('user_ids', $validated)
            ? array_values(array_map('intval', $validated['user_ids'] ?? []))
            : null;
        $nextRoleIds = array_key_exists('role_ids', $validated)
            ? array_values(array_map('intval', $validated['role_ids'] ?? []))
            : null;

        if ($guard->wouldLeaveNoActiveSuperAdminAfterGroupUpdate($group, $nextUserIds, $nextRoleIds)) {
            $errorKey = $nextRoleIds !== null && ! $guard->hasSuperAdminRole($nextRoleIds)
                ? 'role_ids'
                : 'user_ids';

            throw ValidationException::withMessages([
                $errorKey => __('Cannot remove the last super-admin path from a group.'),
            ]);
        }

        $affectedUsers = app(SuperAdminGuardService::class)->usersByIds([...$group->users()->pluck('users.id')->all(), ...($nextUserIds ?? [])]);

        $this->groupMemberDemotions($group, function () use ($group, $validated, $nextUserIds, $nextRoleIds, $affectedUsers, $request): void {
            app(SuperAdminGuardService::class)->guardRoleWrite($affectedUsers, function () use ($group, $validated, $nextUserIds, $nextRoleIds): void {
                $this->verifyAssignments($group->organisation_id, $nextUserIds ?? [], $nextRoleIds ?? []);
                $group->fill([
                    'name' => $validated['name'],
                    'description' => $validated['description'] ?? null,
                ])->save();

                app(ResourceRoleWriteContextService::class)->run($group, function () use ($group, $nextUserIds, $nextRoleIds): void {
                    if ($nextUserIds !== null) {
                        $group->users()->sync($nextUserIds);
                    }

                    if ($nextRoleIds !== null) {
                        $group->roles()->sync($nextRoleIds);
                    }
                });
            }, $request->user(), $nextRoleIds !== null ? 'role_ids' : 'user_ids');
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group updated.')]);

        return to_route('admin.groups.index');
    }

    public function destroy(UserGroup $group): RedirectResponse
    {
        Gate::authorize('delete', $group);

        if (app(SuperAdminGuardService::class)->wouldRemoveLastActiveSuperAdminViaGroups([$group->id])) {
            throw ValidationException::withMessages([
                'group' => __('Cannot delete the group that is the last super-admin path.'),
            ]);
        }

        $this->groupMemberDemotions($group, function () use ($group): void {
            app(SuperAdminGuardService::class)->guardRoleWrite(
                app(SuperAdminGuardService::class)->usersByIds($group->users()->pluck('users.id')->all()),
                fn () => app(ResourceRoleWriteContextService::class)->run($group, function () use ($group): void {
                    $group->delete();
                }),
                request()->user(),
                'group',
            );
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group deleted.')]);

        return to_route('admin.groups.index');
    }

    /**
     * @param  list<int|string>  $userIds
     * @param  list<int|string>  $roleIds
     */
    private function verifyAssignments(?string $organisationId, array $userIds, array $roleIds): void
    {
        if ($organisationId !== null && OrganisationMembership::query()->where('organisation_id', $organisationId)
            ->whereIn('user_id', $userIds)->count() !== count(array_unique($userIds))) {
            throw ValidationException::withMessages(['user_ids' => __('Every group member must belong to this organisation.')]);
        }

        $allowedRoles = Role::query()->whereKey($roleIds)->where('is_assignable', true)
            ->where(fn ($roles) => $roles->whereNull('organisation_id')->orWhere('organisation_id', $organisationId ?? PlatformTeamResolverService::TEAM_ID));

        if ($organisationId !== null) {
            $allowedRoles->where('name', '!=', RoleEnum::SuperAdmin->value);
        }

        if ($allowedRoles->count() !== count(array_unique($roleIds))) {
            throw ValidationException::withMessages(['role_ids' => __('Select roles available to this group.')]);
        }
    }

    /**
     * @param  Closure(): void  $change
     */
    private function groupMemberDemotions(UserGroup $group, Closure $change): void
    {
        app(InstanceAdminDemotionService::class)->track(
            $group->users()->pluck('users.id'),
            InstanceAdminDemotionReasonEnum::GroupChanged,
            $change,
        );
    }
}
