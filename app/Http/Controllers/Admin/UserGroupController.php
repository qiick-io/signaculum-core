<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Database\StablePaginationScope;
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
use App\Services\Access\ResourceAccessGovernanceService;
use App\Services\Authorization\SuperAdminGuardService;
use App\Services\InstanceAdminDemotionService;
use App\Support\InertiaFlashToast;
use App\Support\LiteralSearch;
use App\Support\RequestText;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Qiick\Access\Groups\WriteResourceGroupAction;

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

        $hasInstanceAccess = $perimeter->hasInstanceAccess($actor);
        if (! $hasInstanceAccess) {
            $query->whereIn('organisation_id', $perimeter->organisations($actor, 'manage')->select('organisations.id'));
        }

        $editingGroup = null;
        if (! $wantsJson) {
            $query->with([
                'roles:id,name',
                'users:id,first_name,last_name,email',
            ]);

            // Look up a shared edit link even when its group is off the current list page.
            $edit = RequestText::from($request, 'edit');
            if (! $request->boolean('trashed') && Str::isUuid($edit)) {
                $editingGroup = (clone $query)->where('public_id', $edit)->first();
            }
        }

        if ($request->boolean('trashed')) {
            $query->onlyTrashed();
        }

        LiteralSearch::apply($query, ['name', 'description'], $search);

        $paginator = $query
            ->orderBy($sort, $direction)
            ->tap(new StablePaginationScope($direction))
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
            'editingGroup' => $editingGroup !== null && Gate::allows('update', $editingGroup)
                ? (new UserGroupResource($editingGroup))->toArray($request)
                : null,
            'hasInstanceAccess' => $hasInstanceAccess,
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

        app(SuperAdminGuardService::class)->guardRoleWrite(
            app(SuperAdminGuardService::class)->usersByIds($validated['user_ids'] ?? []),
            function () use ($validated, $organisationId, $request): void {
                $this->verifyAssignments($organisationId, $validated['user_ids'] ?? [], $validated['role_ids'] ?? []);
                $group = new UserGroup([
                    'name' => $validated['name'],
                    'description' => $validated['description'] ?? null,
                ]);

                $group->forceFill(['organisation_id' => $organisationId, 'is_instance' => $organisationId === null])->save();

                app(ResourceAccessGovernanceService::class)->writeGroup($group, $request->user(), ['group-role-sync', 'group-membership'], fn () => app(WriteResourceGroupAction::class)->syncMembershipAndRoles(
                    $group,
                    array_values($validated['user_ids'] ?? []),
                    array_values(array_map('intval', $validated['role_ids'] ?? [])),
                ));
            },
            $request->user(),
            'role_ids',
        );

        InertiaFlashToast::flash('success', __('Group created.'));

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
            app(SuperAdminGuardService::class)->guardRoleWrite($affectedUsers, function () use ($group, $validated, $nextUserIds, $nextRoleIds, $request): void {
                $this->verifyAssignments($group->organisation_id, $nextUserIds ?? [], $nextRoleIds ?? []);
                $group->fill([
                    'name' => $validated['name'],
                    'description' => $validated['description'] ?? null,
                ])->save();

                if ($nextUserIds !== null) {
                    // The atomic writer takes a complete role list, even for a membership-only edit.
                    $roleIds = $nextRoleIds ?? array_values(array_map('intval', $group->roles()->allRelatedIds()->all()));
                    app(ResourceAccessGovernanceService::class)->writeGroup($group, $request->user(), ['group-role-sync', 'group-membership', 'group-member-removal'],
                        fn () => app(WriteResourceGroupAction::class)->syncMembershipAndRoles($group, $nextUserIds, $roleIds));
                } elseif ($nextRoleIds !== null) {
                    app(ResourceAccessGovernanceService::class)->writeGroup($group, $request->user(), ['group-role-sync'],
                        fn () => app(WriteResourceGroupAction::class)->syncRoles($group, $nextRoleIds));
                }
            }, $request->user(), $nextRoleIds !== null ? 'role_ids' : 'user_ids');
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
                fn () => app(ResourceAccessGovernanceService::class)->writeGroup($group, request()->user(), ['group-delete'],
                    fn () => app(WriteResourceGroupAction::class)->delete($group)),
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
