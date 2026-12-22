<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\UserDirectoryEntryData;
use App\Data\UserFilterData;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Builds the admin users list query: search, active/deactivated filter, sort and pagination.
 */
final class UserQueryService
{
    /**
     * @var list<string>
     */
    public const SORTABLE_COLUMNS = ['name', 'email', 'is_active', 'created_at', 'updated_at'];

    public function __construct(private readonly OrganisationPerimeterService $perimeter) {}

    /**
     * @return LengthAwarePaginator<int, User>
     */
    public function paginate(UserFilterData $filters, User $actor): LengthAwarePaginator
    {
        return $this->paginateQuery($filters, $this->perimeter->visibleUsers($actor, 'manage'));
    }

    /** @return LengthAwarePaginator<int, UserDirectoryEntryData> */
    public function paginateDirectory(UserFilterData $filters, User $actor): LengthAwarePaginator
    {
        $query = $this->perimeter->webDirectoryUsers($actor)->with([
            'groups:id,name',
            'roles:id,name',
        ]);
        $user = $query->getModel();
        $morphKey = config()->string('permission.column_names.model_morph_key');

        // A role assignment in any team can affect the package's instance-role verdict.
        $query->addSelect([
            'directory_direct_role' => $user->getConnection()->table(config()->string('permission.table_names.model_has_roles'))
                ->whereColumn($morphKey, 'users.id')
                ->where('model_type', $user->getMorphClass())
                ->select($morphKey)
                ->limit(1),
        ]);
        // A group with no roles is still displayed, but cannot change a user's access.
        $query->withExists([
            'passkeys',
            'groups as directory_has_group_roles' => static fn (Builder $groups) => $groups->whereHas('roles'),
            'permissions as directory_has_direct_permissions',
        ]);

        return $this->paginateQuery($filters, $query)->through(static function (User $user): UserDirectoryEntryData {
            $hasAccessAssignments = $user->getAttribute('directory_direct_role') !== null
                || (bool) $user->getAttribute('directory_has_group_roles')
                || (bool) $user->getAttribute('directory_has_direct_permissions');

            return new UserDirectoryEntryData(
                $user,
                isWithinManagedPerimeter: ! (bool) $user->getAttribute('directory_has_unmanaged_membership'),
                hasAccessAssignments: $hasAccessAssignments,
                holdsSuperAdminRole: $hasAccessAssignments && $user->holdsSuperAdminRole(),
            );
        });
    }

    /**
     * @param  Builder<User>  $query
     * @return LengthAwarePaginator<int, User>
     */
    private function paginateQuery(UserFilterData $filters, Builder $query): LengthAwarePaginator
    {

        if ($filters->search !== '') {
            $term = '%'.$filters->search.'%';
            $like = $query->getModel()->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $query->where(function ($inner) use ($term, $like): void {
                $inner->where('first_name', $like, $term)
                    ->orWhere('last_name', $like, $term)
                    ->orWhere('email', $like, $term);
            });
        }

        if ($filters->status === 'active') {
            $query->where('is_active', true);
        }

        if ($filters->status === 'deactivated') {
            $query->where('is_active', false);
        }

        if ($filters->sort === 'name') {
            $query->orderBy('first_name', $filters->direction)
                ->orderBy('last_name', $filters->direction);
        } else {
            $query->orderBy($filters->sort, $filters->direction);
        }

        return $query
            ->orderByDesc('id')
            ->paginate($filters->perPage)
            ->withQueryString();
    }
}
