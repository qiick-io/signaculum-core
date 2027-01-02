<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Http\Controllers\Admin\ActivityLogController;
use App\Http\Controllers\Admin\AgentController;
use App\Http\Controllers\Admin\ApiKeyController;
use App\Http\Controllers\Admin\ApiKeySecretController;
use App\Http\Controllers\Admin\ApplicationController;
use App\Http\Controllers\Admin\ApplicationSecretController;
use App\Http\Controllers\Admin\GroupMemberOptionsController;
use App\Http\Controllers\Admin\InstanceAdminController;
use App\Http\Controllers\Admin\PreviewApiKeyAccessController;
use App\Http\Controllers\Admin\UserActivationController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\UserGroupController;
use App\Http\Controllers\Admin\UserGroupTrashController;
use App\Http\Controllers\Admin\UserImpersonationController;
use App\Http\Controllers\Admin\UserLockoutController;
use App\Http\Controllers\Admin\UserTwoFactorController;
use Illuminate\Support\Facades\Route;

/*
 * Instance-admin surfaces. Authorization is per request (policies); the UI only hides the nav.
 *
 * A route that binds a record also names the permission its policy requires: the `permission`
 * middleware runs before route-model binding (bootstrap/app.php), so a user without it gets 403
 * whether the record exists or not, instead of a 404 that reveals which ids exist.
 */
Route::middleware(['auth', 'verified'])->prefix('admin')->name('admin.')->whereUuid(['apiKey', 'application'])->group(function (): void {
    Route::get('users', [UserController::class, 'index'])->name('users.index');
    Route::post('users', [UserController::class, 'store'])->name('users.store');
    Route::put('users/{user}', [UserController::class, 'update'])->whereNumber('user')->name('users.update')->middleware('permission:'.PermissionEnum::CanEditUsers->value);
    Route::put('users/{user}/activation', [UserActivationController::class, 'update'])->whereNumber('user')->name('users.activation.update')->middleware('permission:'.PermissionEnum::CanEditUsers->value);
    Route::delete('users/{user}/lockout', [UserLockoutController::class, 'destroy'])->whereNumber('user')->name('users.lockout.destroy')->middleware('permission:'.PermissionEnum::CanEditUsers->value);
    Route::delete('users/{user}/two-factor', [UserTwoFactorController::class, 'destroy'])->whereNumber('user')->name('users.two-factor.destroy')->middleware('permission:'.PermissionEnum::CanEditUsers->value);
    Route::put('users/{user}/instance-admin', [InstanceAdminController::class, 'update'])->whereNumber('user')->name('users.instance-admin.update')->middleware('permission:'.PermissionEnum::CanEditUsers->value);
    Route::post('users/{user}/impersonation', [UserImpersonationController::class, 'store'])->whereNumber('user')->name('users.impersonation.store')->middleware('permission:'.PermissionEnum::CanImpersonateUsers->value);

    Route::get('applications', [ApplicationController::class, 'index'])->name('applications.index');
    Route::post('applications', [ApplicationController::class, 'store'])->name('applications.store');
    Route::put('applications/{application}', [ApplicationController::class, 'update'])->name('applications.update')->middleware('permission:'.PermissionEnum::CanEditApplications->value);
    Route::put('applications/{application}/secret', [ApplicationSecretController::class, 'update'])->name('applications.secret.update')->middleware('permission:'.PermissionEnum::CanEditApplications->value);
    Route::delete('applications/{application}', [ApplicationController::class, 'destroy'])->name('applications.destroy')->middleware('permission:'.PermissionEnum::CanDeleteApplications->value);

    Route::get('activity-logs', [ActivityLogController::class, 'index'])->name('activity-logs.index');
    Route::get('activity-logs/export', [ActivityLogController::class, 'export'])->name('activity-logs.export');

    Route::get('groups', [UserGroupController::class, 'index'])->name('groups.index');
    Route::get('groups/member-options', GroupMemberOptionsController::class)->name('groups.member-options');
    Route::post('groups', [UserGroupController::class, 'store'])->name('groups.store');
    Route::put('groups/{group}', [UserGroupController::class, 'update'])->name('groups.update')->middleware('permission:'.PermissionEnum::CanEditGroups->value)->whereUuid('group');
    Route::delete('groups/{group}', [UserGroupController::class, 'destroy'])->name('groups.destroy')->middleware('permission:'.PermissionEnum::CanDeleteGroups->value)->whereUuid('group');
    Route::post('groups/{group}/restore', [UserGroupTrashController::class, 'restore'])->name('groups.restore')->whereUuid('group');
    Route::delete('groups/{group}/force', [UserGroupTrashController::class, 'forceDestroy'])->name('groups.force-destroy')->whereUuid('group');
    Route::post('groups/bulk', [UserGroupTrashController::class, 'bulk'])->name('groups.bulk');

    Route::get('api-keys', [ApiKeyController::class, 'index'])->name('api-keys.index');
    Route::get('api-keys/effective-access', PreviewApiKeyAccessController::class)->name('api-keys.effective-access');
    Route::post('api-keys', [ApiKeyController::class, 'store'])->name('api-keys.store');
    Route::put('api-keys/{apiKey}/secret', [ApiKeySecretController::class, 'update'])->name('api-keys.secret.update')->middleware('permission:'.PermissionEnum::CanManageApiKeys->value);
    Route::delete('api-keys/{apiKey}', [ApiKeyController::class, 'destroy'])->name('api-keys.destroy')->middleware('permission:'.PermissionEnum::CanManageApiKeys->value);

    Route::get('agents', [AgentController::class, 'index'])->name('agents.index')->middleware('permission:'.PermissionEnum::CanShowAgents->value);
    Route::get('agents/organisation-options', [AgentController::class, 'organisationOptions'])->name('agents.organisation-options')->middleware('permission:'.PermissionEnum::CanManageAgents->value);
    Route::post('agents', [AgentController::class, 'store'])->name('agents.store')->middleware('permission:'.PermissionEnum::CanManageAgents->value);
    Route::delete('agents/{agent}', [AgentController::class, 'destroy'])->name('agents.destroy')->middleware('permission:'.PermissionEnum::CanManageAgents->value)->whereUuid('agent');
});
