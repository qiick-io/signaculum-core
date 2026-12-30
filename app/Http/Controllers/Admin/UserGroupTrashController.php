<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BulkUserGroupActionRequest;
use App\Http\Requests\Admin\ForceDeleteUserGroupRequest;
use App\Models\UserGroup;
use App\Services\Access\ResourceAccessGovernanceService;
use App\Services\Authorization\SuperAdminGuardService;
use App\Support\InertiaFlashToast;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\Access\Groups\WriteResourceGroupAction;

/**
 * Restore and permanent delete for soft-deleted user groups.
 */
class UserGroupTrashController extends Controller
{
    public function restore(string $group): RedirectResponse
    {
        Gate::authorize('restoreAny', UserGroup::class);
        $userGroup = UserGroup::onlyTrashed()->where('public_id', $group)->firstOrFail();
        Gate::authorize('restore', $userGroup);
        // A restored group grants its roles again: the same rules as any other role write.
        $this->restoreOrRejectNameConflict(fn () => app(SuperAdminGuardService::class)->guardRoleWrite(
            app(SuperAdminGuardService::class)->usersByIds($userGroup->users()->pluck('users.id')->all()),
            fn () => app(ResourceAccessGovernanceService::class)->writeGroup($userGroup, request()->user(), ['group-restore'],
                fn () => app(WriteResourceGroupAction::class)->restore($userGroup)),
            request()->user(),
            'group',
        )
        );

        InertiaFlashToast::flash('success', __('Group restored.'));

        return to_route('admin.groups.index', ['trashed' => 1]);
    }

    public function forceDestroy(ForceDeleteUserGroupRequest $request): RedirectResponse
    {
        $userGroup = $request->userGroup();

        if (app(SuperAdminGuardService::class)->wouldRemoveLastActiveSuperAdminViaGroups([$userGroup->id])) {
            throw ValidationException::withMessages([
                'group' => __('Cannot permanently delete the group that is the last super-admin path.'),
            ]);
        }

        app(ResourceAccessGovernanceService::class)->writeGroup($userGroup, $request->user(), ['group-force-delete'],
            fn () => app(WriteResourceGroupAction::class)->forceDelete($userGroup));
        app(EffectivePermissionResolver::class)->forget();

        InertiaFlashToast::flash('success', __('Group permanently deleted.'));

        return to_route('admin.groups.index', ['trashed' => 1]);
    }

    public function bulk(BulkUserGroupActionRequest $request): RedirectResponse
    {
        $action = $request->string('action')->toString();
        $groups = UserGroup::onlyTrashed()->whereIn('public_id', $request->validated('ids'))->orderBy('id')->get();

        if ($action !== 'restore' && app(SuperAdminGuardService::class)->wouldRemoveLastActiveSuperAdminViaGroups($groups->modelKeys())) {
            throw ValidationException::withMessages([
                'ids' => __('Cannot permanently delete the group that is the last super-admin path.'),
            ]);
        }

        $ability = $action === 'restore' ? 'restore' : 'forceDelete';

        // Every group is authorized before any is touched: a permanent deletion cannot be
        // undone, so a batch the actor may only partly handle changes nothing.
        foreach ($groups as $group) {
            Gate::authorize($ability, $group);
        }

        $memberIds = $groups->flatMap(fn (UserGroup $group) => $group->users()->pluck('users.id'))->all();

        $this->restoreOrRejectNameConflict(fn () => app(SuperAdminGuardService::class)->guardRoleWrite(app(SuperAdminGuardService::class)->usersByIds($memberIds), function () use ($groups, $action, $request): void {
            $writer = app(WriteResourceGroupAction::class);
            $governance = app(ResourceAccessGovernanceService::class);
            foreach ($groups as $group) {
                if ($action === 'restore') {
                    $governance->writeGroup($group, $request->user(), ['group-restore'], fn () => $writer->restore($group));
                } else {
                    $governance->writeGroup($group, $request->user(), ['group-force-delete'], fn () => $writer->forceDelete($group));
                }
            }
        }, $request->user(), 'ids')
        );

        app(EffectivePermissionResolver::class)->forget();

        InertiaFlashToast::flash('success', $action === 'restore' ? __('Groups restored.') : __('Groups permanently deleted.'));

        return to_route('admin.groups.index', ['trashed' => 1]);
    }

    /** @param \Closure(): void $write */
    private function restoreOrRejectNameConflict(\Closure $write): void
    {
        try {
            $write();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['group' => __('A group with this name already exists in the organisation.')]);
        }
    }
}
