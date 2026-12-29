<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Database\StablePaginationScope;
use App\Enums\PermissionEnum;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Permission;

/**
 * Access → Permissions: read-only catalogue of synced permissions and the roles that hold them.
 * Mutations stay on `signaculum:sync-permissions` and the role/group screens.
 */
final class PermissionsSettingsController extends Controller
{
    public function index(Request $request): Response
    {
        $knownPermissions = collect(PermissionEnum::cases())
            ->mapWithKeys(static fn (PermissionEnum $permission): array => [
                $permission->value => $permission->resource(),
            ]);

        $permissions = Permission::query()
            ->with('roles:id,name')
            ->orderBy('name')
            ->tap(new StablePaginationScope)
            ->paginate(perPage: $this->perPage($request))
            ->withQueryString()
            ->through(static function (Permission $permission) use ($knownPermissions): array {
                return [
                    'id' => $permission->id,
                    'name' => $permission->name,
                    'guard_name' => $permission->guard_name,
                    'resource' => $knownPermissions->get($permission->name),
                    'roles' => $permission->roles->pluck('name')->sort()->values()->all(),
                ];
            });

        return Inertia::render('settings/permissions', [
            'permissions' => $permissions,
        ]);
    }

    private function perPage(Request $request): int
    {
        $perPage = (int) $request->integer('per_page', 25);

        return max(10, min(100, $perPage > 0 ? $perPage : 25));
    }
}
