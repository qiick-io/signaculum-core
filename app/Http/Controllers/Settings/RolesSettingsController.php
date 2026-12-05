<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Role;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Access → Roles: read-only catalogue of Spatie roles and their permission counts.
 * Create/edit stays on Users and Groups (Signaculum organisation access model).
 */
final class RolesSettingsController extends Controller
{
    public function index(Request $request): Response
    {
        $roles = Role::query()
            ->with(['permissions' => static fn ($permissionQuery) => $permissionQuery->orderBy('name')])
            ->withCount('permissions')
            ->orderBy('name')
            ->paginate(perPage: $this->perPage($request))
            ->withQueryString()
            ->through(static fn (Role $role): array => [
                'id' => $role->id,
                'name' => $role->name,
                'guard_name' => $role->guard_name,
                'is_system' => (bool) $role->is_system,
                'permissions_count' => $role->permissions_count,
                'permissions' => $role->permissions->pluck('name')->values()->all(),
            ]);

        return Inertia::render('settings/roles', [
            'roles' => $roles,
        ]);
    }

    private function perPage(Request $request): int
    {
        $perPage = (int) $request->integer('per_page', 25);

        return max(10, min(100, $perPage > 0 ? $perPage : 25));
    }
}
