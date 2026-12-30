<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Enums\RoleEnum;
use App\Models\User;
use App\Models\UserGroup;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Qiick\Access\Contracts\ActorResolverContract;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\Access\ExclusiveSuperAdmin;
use Qiick\Access\ExclusiveSuperAdminException;
use Qiick\Access\Rules\ExclusiveSuperAdminRoleRule;
use Qiick\Access\SuperAdminGuard;
use Spatie\Permission\Models\Role;

/**
 * Keeps the super-admin role out of reach of delegated administrators.
 *
 * `can-edit-users` / `can-edit-groups` holders may manage ordinary accounts, but
 * granting super-admin (directly or through a group), or editing / deleting an
 * existing super-admin, requires the acting user to be a super-admin. Without
 * this guard any user manager could promote themselves past `Gate::before`.
 *
 * Copied from externa-core (app-ui roles-and-permissions / #206) and extended for
 * active last-super-admin counting (direct ∪ group).
 *
 * A list with an unreadable id counts as one that touches super-admin access, so a check
 * never covers fewer records than the write.
 */
class SuperAdminGuardService
{
    /** A submitted record id: a positive integer, or its digits as a browser form sends them. */
    public const string RECORD_ID_PATTERN = '/^[1-9][0-9]*$/';

    public function __construct(
        private EffectivePermissionResolver $permissionResolver,
        private ActorResolverContract $actorResolver,
        private ExclusiveSuperAdmin $exclusiveSuperAdmin,
        private SuperAdminGuard $packageGuard,
    ) {}

    /**
     * Runs a role or group write the way qiick/laravel-access 0.1.0-beta.3 requires
     * (ExclusiveSuperAdmin::write()): every affected user locked, super-admin held alone or not
     * at all afterwards, and a write that makes someone an effective super-admin refused unless
     * the actor may manage super-admins (`null` only for trusted console writes). Around it,
     * SuperAdminGuard::wouldLeaveNoActiveSuperAdmin() rolls the write back when it would leave
     * no active effective super-admin. Both checks read the state the write produced, so a mixed
     * holder (no bypass) never counts as the remaining super-admin.
     *
     * @param  list<User>  $affectedUsers  every user whose roles the write changes: for a group, every member before and after
     * @param  Closure(): mixed  $write
     *
     * @throws ValidationException under `$errorKey`, after the rollback
     */
    public function guardRoleWrite(array $affectedUsers, Closure $write, ?User $actor, string $errorKey): void
    {
        $affectedUsers = array_values(collect($affectedUsers)->unique(fn (User $user): int => (int) $user->getKey())->all());

        try {
            $wouldLeaveNone = $this->packageGuard->wouldLeaveNoActiveSuperAdmin(
                fn (): mixed => $affectedUsers === []
                    ? DB::transaction($write)
                    : $this->exclusiveSuperAdmin->write($affectedUsers, $write, $actor),
            );
        } catch (ExclusiveSuperAdminException) {
            $this->permissionResolver->forget();

            throw ValidationException::withMessages([
                $errorKey => __('The super-admin role cannot be combined with other roles, and only a super-admin can grant it.'),
            ]);
        }

        $this->permissionResolver->forget();

        if ($wouldLeaveNone) {
            throw ValidationException::withMessages([
                $errorKey => __('At least one super-admin must remain.'),
            ]);
        }
    }

    /**
     * The input-boundary half of the rule (ExclusiveSuperAdminRoleRule): a group's role list,
     * given as ids, resolved to names, must not hold super-admin next to another role, since
     * every member would hold both. guardRoleWrite() still checks each member's whole state.
     *
     * @param  array<int, mixed>  $roleIds
     * @return list<string> the validation messages
     */
    public function exclusiveRoleErrors(array $roleIds): array
    {
        // An unreadable id already fails the request's RECORD_ID_PATTERN rule.
        $roleNames = Role::query()->whereIn('id', $this->integerIds($roleIds) ?? [])->pluck('name')->all();

        return array_values(Validator::make(['roles' => $roleNames], ['roles' => ['array', new ExclusiveSuperAdminRoleRule]])->errors()->all());
    }

    /**
     * The users a group write affects, from member ids (strings or ints), for guardRoleWrite().
     *
     * @param  array<int, mixed>  $userIds
     * @return list<User>
     */
    public function usersByIds(array $userIds): array
    {
        $userIds = array_values(array_unique($this->integerIds($userIds)
            ?? throw new InvalidArgumentException('Affected user ids must be validated record ids.')));

        return $userIds === [] ? [] : array_values(User::query()->whereKey($userIds)->get()->all());
    }

    /**
     * Whether the actor may grant, revoke, or manage super-admin access. Never for an API actor
     * (an Admin API key, an OAuth grant), whichever admin it acts as: a scoped credential carries
     * no super-admin authority, as the package's Gate::before already rules for permissions.
     */
    public function canManageSuperAdmins(?User $actor): bool
    {
        if ($actor === null || $this->actorResolver->current()->isApiActor()) {
            return false;
        }

        return $this->permissionResolver->isSuperAdmin($actor);
    }

    /**
     * Whether the actor is blocked from editing or deleting the target account.
     */
    public function isProtectedFrom(?User $actor, User $target): bool
    {
        // The assignment, not the bypass (as the package guard): a mixed holder whose bypass is
        // withheld stays out of an ordinary admin's reach.
        return ! $this->canManageSuperAdmins($actor) && $this->permissionResolver->holdsSuperAdminRole($target);
    }

    /**
     * Active effective super-admins (directly or via a live group): a holder of super-admin
     * together with another role gets no bypass since qiick/laravel-access 0.1.0-beta.3, so it
     * never counts as a remaining super-admin.
     *
     * @param  list<int>  $exceptUserIds
     * @param  CarbonInterface|null  $instant  the moment to judge memberships at; now when null
     */
    public function countActiveSuperAdmins(array $exceptUserIds = [], ?CarbonInterface $instant = null): int
    {
        $instant ??= now();
        $isSuperAdminRole = fn (Builder $roleQuery) => $roleQuery->where('name', RoleEnum::SuperAdmin->value);

        return User::query()
            ->where('is_active', true)
            ->when($exceptUserIds !== [], fn (Builder $query) => $query->whereKeyNot($exceptUserIds))
            ->where(fn (Builder $userQuery) => $userQuery
                ->whereHas('roles', $isSuperAdminRole)
                ->orWhereHas('groups', fn (Builder $groupQuery) => $this->grantingSuperAdmin($groupQuery, $instant)))
            ->get()
            ->filter(fn (User $holder): bool => $this->permissionResolver->isSuperAdmin($holder))
            ->count();
    }

    /**
     * Whether `$user` is the sole active super-admin (direct or via group).
     */
    public function isLastActiveSuperAdmin(User $user): bool
    {
        if (! $user->is_active || ! $this->permissionResolver->isSuperAdmin($user)) {
            return false;
        }

        return $this->countActiveSuperAdmins() === 1;
    }

    /**
     * The groups that give the user the super-admin role now. Only a group edit takes that away.
     *
     * @return list<string>
     */
    public function superAdminGroupNames(User $user): array
    {
        return array_values($this->grantingSuperAdmin($user->groups()->getQuery(), now())
            ->orderBy('user_groups.name')
            ->get(['user_groups.name'])
            ->map(static fn (UserGroup $group): string => $group->name)
            ->all());
    }

    /**
     * Whether applying the next membership and roles on `$group` would leave zero active super-admins.
     *
     * @param  list<int>|null  $nextUserIds  null keeps the current members
     * @param  list<int>|null  $nextRoleIds  null keeps the current roles
     */
    public function wouldLeaveNoActiveSuperAdminAfterGroupUpdate(
        UserGroup $group,
        ?array $nextUserIds,
        ?array $nextRoleIds,
    ): bool {
        $instant = now();

        if ($this->countActiveSuperAdmins(instant: $instant) === 0) {
            return false;
        }

        // sync() keeps a retained member's window and attaches a new one without: after the edit,
        // the members granting the role are the listed ones minus those not active now.
        $inactiveMemberIds = $group->users()
            ->whereNot(fn (Builder $membershipQuery) => $this->activeMembership($membershipQuery, $instant))
            ->pluck('users.id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $resolvedUserIds = array_values(array_diff(
            $nextUserIds ?? $group->users()->pluck('users.id')->map(fn ($id): int => (int) $id)->all(),
            $inactiveMemberIds,
        ));
        $resolvedRoleIds = $nextRoleIds ?? $group->roles()->pluck('roles.id')->map(fn ($id): int => (int) $id)->all();
        // Only an instance group's super-admin role counts (the package's instanceRoleIdsFor()).
        $groupKeepsSuperAdmin = $group->is_instance && $this->hasSuperAdminRole($resolvedRoleIds);
        $isSuperAdminRole = fn (Builder $roleQuery) => $roleQuery->where('name', RoleEnum::SuperAdmin->value);

        $remaining = User::query()
            ->where('is_active', true)
            ->where(function (Builder $userQuery) use ($group, $resolvedUserIds, $groupKeepsSuperAdmin, $isSuperAdminRole, $instant): void {
                $userQuery
                    ->whereHas('roles', $isSuperAdminRole)
                    ->orWhereHas(
                        'groups',
                        fn (Builder $groupQuery) => $this->grantingSuperAdmin($groupQuery->whereKeyNot($group->id), $instant),
                    );

                if ($groupKeepsSuperAdmin && $resolvedUserIds !== []) {
                    $userQuery->orWhereIn('id', $resolvedUserIds);
                }
            })
            ->count();

        return $remaining === 0;
    }

    /**
     * Whether removing these groups (or stripping their roles) would leave zero active super-admins.
     *
     * @param  array<int, mixed>  $groupIds
     */
    public function wouldRemoveLastActiveSuperAdminViaGroups(array $groupIds): bool
    {
        $groupIds = $this->integerIds($groupIds);

        if ($groupIds === null) {
            return true;
        }

        if ($groupIds === [] || ! $this->hasSuperAdminGroup($groupIds)) {
            return false;
        }

        $instant = now();
        $memberIds = User::query()
            ->where('is_active', true)
            ->whereHas('groups', fn (Builder $groupQuery) => $this->grantingSuperAdmin($groupQuery->whereIn('user_groups.id', $groupIds), $instant))
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($memberIds === []) {
            return false;
        }

        // Members who only get super-admin through these groups (no other path).
        $solelyViaTheseGroups = 0;

        foreach ($memberIds as $memberId) {
            $member = User::query()->find($memberId);

            if ($member === null || ! $this->permissionResolver->isSuperAdmin($member)) {
                continue;
            }

            $hasDirect = $member->roles()->where('name', RoleEnum::SuperAdmin->value)->exists();
            $hasOtherGroup = $this->grantingSuperAdmin($member->groups()->whereNotIn('user_groups.id', $groupIds)->getQuery(), $instant)->exists();

            if (! $hasDirect && ! $hasOtherGroup) {
                $solelyViaTheseGroups++;
            }
        }

        if ($solelyViaTheseGroups === 0) {
            return false;
        }

        return $this->countActiveSuperAdmins(instant: $instant) <= $solelyViaTheseGroups;
    }

    /**
     * Groups through which a member is a super-admin, by the same rules as qiick/laravel-access'
     * resolver (EloquentGroupRoleSource::instanceRoleIdsFor()): a live instance group holding
     * the role, with a membership that has started and has not expired. Soft-deleted groups are
     * left out by the model's scope. For a query on the user's `groups` relation (the pivot is joined).
     *
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $groupQuery
     * @return TBuilder
     */
    private function grantingSuperAdmin(Builder $groupQuery, CarbonInterface $instant): Builder
    {
        return $groupQuery
            ->where('user_groups.is_instance', true)
            ->where(fn (Builder $membershipQuery) => $this->activeMembership($membershipQuery, $instant))
            ->whereHas('roles', fn (Builder $roleQuery) => $roleQuery->where('name', RoleEnum::SuperAdmin->value));
    }

    /**
     * A membership active at `$instant`: started, or without a start, and not expired (the pivot
     * `user_group_user`). Each check reads the clock once and passes it here: with two reads, a
     * membership that ends and one that starts in the same second could both be missed.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $membershipQuery
     * @return Builder<TModel>
     */
    private function activeMembership(Builder $membershipQuery, CarbonInterface $instant): Builder
    {
        return $membershipQuery
            ->where(fn (Builder $starts) => $starts
                ->whereNull('user_group_user.starts_at')
                ->orWhere('user_group_user.starts_at', '<=', $instant))
            ->where(fn (Builder $expires) => $expires
                ->whereNull('user_group_user.expires_at')
                ->orWhere('user_group_user.expires_at', '>', $instant));
    }

    /**
     * Whether any of the given role ids is the super-admin role.
     *
     * @param  array<int, mixed>  $roleIds
     */
    public function hasSuperAdminRole(array $roleIds): bool
    {
        $ids = $this->integerIds($roleIds);

        return $ids === null || Role::query()
            ->whereIn('id', $ids)
            ->where('name', RoleEnum::SuperAdmin->value)
            ->exists();
    }

    /**
     * Whether any of the given role names is the super-admin role.
     *
     * @param  array<int, string>  $roleNames
     */
    public function hasSuperAdminRoleName(array $roleNames): bool
    {
        return in_array(RoleEnum::SuperAdmin->value, $roleNames, true);
    }

    /**
     * Whether any of the given groups (including soft-deleted ones) grants the super-admin role to its members.
     *
     * @param  array<int, mixed>  $groupIds
     */
    public function hasSuperAdminGroup(array $groupIds): bool
    {
        $ids = $this->integerIds($groupIds);

        return $ids === null || UserGroup::withTrashed()
            ->whereIn('id', $ids)
            ->whereHas('roles', fn (Builder $roleQuery) => $roleQuery->where('name', RoleEnum::SuperAdmin->value))
            ->exists();
    }

    /**
     * Whether any of the given users is a super-admin, directly or via a group.
     *
     * @param  array<int, mixed>  $userIds
     */
    public function hasSuperAdminUser(array $userIds): bool
    {
        $instant = now();
        $ids = $this->integerIds($userIds);

        return $ids === null || User::query()
            ->whereIn('id', $ids)
            ->where(fn (Builder $userQuery) => $userQuery
                ->whereHas('roles', fn (Builder $roleQuery) => $roleQuery->where('name', RoleEnum::SuperAdmin->value))
                ->orWhereHas('groups', fn (Builder $groupQuery) => $this->grantingSuperAdmin($groupQuery, $instant)))
            ->exists();
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return list<int>|null null when an id is unreadable
     */
    private function integerIds(array $ids): ?array
    {
        $readableIds = array_filter($ids, static fn (mixed $id): bool => is_int($id)
            ? $id > 0
            : is_string($id) && preg_match(self::RECORD_ID_PATTERN, $id) === 1);

        return count($readableIds) === count($ids) ? array_values(array_map(intval(...), $readableIds)) : null;
    }
}
