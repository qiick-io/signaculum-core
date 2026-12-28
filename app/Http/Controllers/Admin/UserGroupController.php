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
use App\Services\Access\OrganisationOwnerAuthorizationService;
use App\Services\Access\OrganisationPerimeterService;
use App\Services\Access\PlatformTeamResolverService;
use App\Services\Authorization\RoleGrantService;
use App\Services\Authorization\SuperAdminGuardService;
use App\Services\InstanceAdminDemotionService;
use App\Services\StepUp\SignaculumStepUpActionService;
use App\Support\InertiaFlashToast;
use App\Support\LiteralSearch;
use App\Support\RequestText;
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
        $sort = match (RequestText::from($request, 'sort')) {
            'created_at' => 'created_at',
            'updated_at' => 'updated_at',
            default => 'name',
        };
        $direction = strtolower(RequestText::from($request, 'direction')) === 'desc' ? 'desc' : 'asc';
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

        LiteralSearch::apply($query, ['name', 'description'], $search);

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
        ]);
    }

    public function store(StoreUserGroupRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $organisationId = $request->organisationBoundary();
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        app(SuperAdminGuardService::class)->guardRoleWrite(
            app(SuperAdminGuardService::class)->usersByIds($validated['user_ids'] ?? []),
            function () use ($actor, $validated, $organisationId): void {
                $this->verifyAssignments($actor, $organisationId, $validated['user_ids'] ?? [], $validated['role_ids'] ?? []);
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
            $actor,
            'role_ids',
        );

        InertiaFlashToast::flash('success', __('Group created.'));

        return to_route('admin.groups.index');
    }

    public function update(UpdateUserGroupRequest $request, UserGroup $group): RedirectResponse
    {
        $validated = $request->validated();
        $guard = app(SuperAdminGuardService::class);
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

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

        $this->groupMemberDemotions($group, function () use ($actor, $group, $validated, $nextUserIds, $nextRoleIds, $affectedUsers, $request): void {
            app(SuperAdminGuardService::class)->guardRoleWrite($affectedUsers, function () use ($actor, $group, $validated, $nextUserIds, $nextRoleIds, $request): void {
                $group = UserGroup::query()->lockForUpdate()->findOrFail($group->id);
                Gate::forUser($actor)->authorize('update', $group);
                $request->route()?->setParameter('group', $group);

                if ($request->attributes->get(OrganisationOwnerAuthorizationService::CONFIRMED_ATTRIBUTE) !== true
                    && app(SignaculumStepUpActionService::class)->requiresConfirmation($request, $actor)) {
                    throw ValidationException::withMessages(['role_ids' => __('The group changed while you were editing it. Reload the page and try again.')]);
                }

                $this->verifyAssignments($actor, $group->organisation_id, $nextUserIds ?? [], $nextRoleIds
                    ?? ($nextUserIds === null ? [] : array_values($group->roles()->pluck('roles.id')->map(intval(...))->all())));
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
            }, $actor, $nextRoleIds !== null ? 'role_ids' : 'user_ids');
        });

        InertiaFlashToast::flash('success', __('Group updated.'));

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

        InertiaFlashToast::flash('success', __('Group deleted.'));

        return to_route('admin.groups.index');
    }

    /**
     * @param  list<int|string>  $userIds
     * @param  list<int|string>  $roleIds
     */
    private function verifyAssignments(User $actor, ?string $organisationId, array $userIds, array $roleIds): void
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

        if (! app(RoleGrantService::class)->canGrantRoles($actor, $roleIds, $organisationId)) {
            throw ValidationException::withMessages(['role_ids' => __('You can only grant roles whose permissions you hold.')]);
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
