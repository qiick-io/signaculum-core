<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BulkUserGroupActionRequest;
use App\Models\UserGroup;
use App\Services\Authorization\SuperAdminGuardService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\Access\Resources\ResourceRoleWriteContextService;

/**
 * Restore and permanent delete for soft-deleted user groups.
 */
class UserGroupTrashController extends Controller
{
    public function restore(int $group): RedirectResponse
    {
        Gate::authorize('restoreAny', UserGroup::class);
        $userGroup = UserGroup::onlyTrashed()->findOrFail($group);
        Gate::authorize('restore', $userGroup);
        // A restored group grants its roles again: the same rules as any other role write.
        $this->restoreOrRejectNameConflict(fn () => app(SuperAdminGuardService::class)->guardRoleWrite(
            app(SuperAdminGuardService::class)->usersByIds($userGroup->users()->pluck('users.id')->all()),
            fn () => app(ResourceRoleWriteContextService::class)->run($userGroup, function () use ($userGroup): void {
                $userGroup->restore();
            }),
            request()->user(),
            'group',
        )
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group restored.')]);

        return to_route('admin.groups.index', ['trashed' => 1]);
    }

    public function forceDestroy(int $group): RedirectResponse
    {
        Gate::authorize('forceDeleteAny', UserGroup::class);
        $userGroup = UserGroup::onlyTrashed()->findOrFail($group);
        Gate::authorize('forceDelete', $userGroup);

        if (app(SuperAdminGuardService::class)->wouldRemoveLastActiveSuperAdminViaGroups([$userGroup->id])) {
            throw ValidationException::withMessages([
                'group' => __('Cannot permanently delete the group that is the last super-admin path.'),
            ]);
        }

        $userGroup->getConnection()->transaction(fn () => app(ResourceRoleWriteContextService::class)->run($userGroup, function () use ($userGroup): void {
            $userGroup->forceDelete();
        }));
        app(EffectivePermissionResolver::class)->forget();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group permanently deleted.')]);

        return to_route('admin.groups.index', ['trashed' => 1]);
    }

    public function bulk(BulkUserGroupActionRequest $request): RedirectResponse
    {
        $ids = $request->input('ids', []);
        $action = $request->string('action')->toString();
        $groups = UserGroup::onlyTrashed()->whereIn('id', $ids)->get();

        if ($action !== 'restore' && app(SuperAdminGuardService::class)->wouldRemoveLastActiveSuperAdminViaGroups($ids)) {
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

        $this->restoreOrRejectNameConflict(fn () => app(SuperAdminGuardService::class)->guardRoleWrite(app(SuperAdminGuardService::class)->usersByIds($memberIds), function () use ($groups, $action): void {
            foreach ($groups as $group) {
                app(ResourceRoleWriteContextService::class)->run($group, function () use ($action, $group): void {
                    if ($action === 'restore') {
                        $group->restore();
                    } else {
                        $group->forceDelete();
                    }
                });
            }
        }, $request->user(), 'ids')
        );

        app(EffectivePermissionResolver::class)->forget();

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $action === 'restore' ? __('Groups restored.') : __('Groups permanently deleted.'),
        ]);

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
