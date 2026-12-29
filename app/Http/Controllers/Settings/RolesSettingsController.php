<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Database\StablePaginationScope;
use App\Http\Controllers\Controller;
use App\Models\Organisation;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Access → Roles: read-only catalogue of Spatie roles and their permission counts.
 * Create/edit stays on Users and Groups (Signaculum organisation access model).
 * Spatie teams are on (`organisation_id`), so the list includes an organisation column.
 */
final class RolesSettingsController extends Controller
{
    public function index(Request $request): Response
    {
        $roles = Role::query()
            ->with(['permissions' => static fn ($permissionQuery) => $permissionQuery->select(['permissions.id', 'permissions.name'])->orderBy('name')])
            ->orderBy('name')
            ->tap(new StablePaginationScope)
            ->paginate(perPage: $this->perPage($request))
            ->withQueryString();

        /** @var Collection<string, string> $organisationNamesById */
        $organisationNamesById = Organisation::query()
            ->whereIn(
                'id',
                collect($roles->items())
                    ->pluck('organisation_id')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all(),
            )
            ->pluck('name', 'id');

        $roles = $roles->through(static function (Role $role) use ($organisationNamesById): array {
            $organisationId = $role->getAttribute('organisation_id');
            $organisationKey = is_string($organisationId) ? $organisationId : null;

            return [
                'id' => $role->id,
                'name' => $role->name,
                'guard_name' => $role->guard_name,
                'is_system' => (bool) $role->is_system,
                'organisation_id' => $organisationKey,
                'organisation_name' => $organisationKey !== null
                    ? ($organisationNamesById[$organisationKey] ?? null)
                    : null,
                'permissions_count' => $role->permissions->count(),
                'permissions' => $role->permissions->pluck('name')->values()->all(),
            ];
        });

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
