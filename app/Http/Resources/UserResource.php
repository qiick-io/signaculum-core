<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Data\UserDirectoryEntryData;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * One row of the admin users list and its create/edit drawer payload.
 */
final class UserResource extends JsonResource
{
    /**
     * @return array{
     *     id: int,
     *     first_name: string,
     *     last_name: string|null,
     *     name: string,
     *     email: string,
     *     username: string|null,
     *     is_active: bool,
     *     is_locked: bool,
     *     is_instance_admin: bool,
     *     has_two_factor: bool,
     *     email_verified_at: string|null,
     *     created_at: string|null,
     *     updated_at: string|null,
     *     can_update: bool,
     *     can_impersonate: bool,
     *     roles: list<array{id: int, name: string}>,
     *     groups: list<array{id: int, name: string}>
     * }
     */
    public function toArray(Request $request): array
    {
        /** @var UserDirectoryEntryData $entry */
        $entry = $this->resource;
        $user = $entry->user;

        /** @var list<array{id: int, name: string}> $roles */
        $roles = [];

        if ($user->relationLoaded('roles')) {
            foreach ($user->roles as $role) {
                $roles[] = [
                    'id' => (int) $role->getKey(),
                    'name' => (string) $role->getAttribute('name'),
                ];
            }
        }

        /** @var list<array{id: int, name: string}> $groups */
        $groups = [];

        if ($user->relationLoaded('groups')) {
            foreach ($user->groups as $group) {
                $groups[] = [
                    'id' => (int) $group->getKey(),
                    'name' => (string) $group->getAttribute('name'),
                ];
            }
        }

        return [
            'id' => $user->id,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'name' => $user->name,
            'email' => $user->email,
            'username' => $user->username,
            'is_active' => (bool) $user->is_active,
            'is_locked' => $user->locked_until !== null && $user->locked_until->isFuture(),
            'is_instance_admin' => $entry->hasAccessAssignments && $user->holdsSuperAdminRole(),
            'has_two_factor' => $user->hasEnabledTwoFactorAuthentication() || (bool) $user->getAttribute('passkeys_exists'),
            'email_verified_at' => $user->email_verified_at?->toIso8601String(),
            'created_at' => $user->created_at?->toIso8601String(),
            'updated_at' => $user->updated_at?->toIso8601String(),
            'can_update' => Gate::allows('canUpdateDirectoryEntry', [User::class, $entry]),
            'can_impersonate' => Gate::allows('canImpersonateDirectoryEntry', [User::class, $entry]),
            'roles' => $roles,
            'groups' => $groups,
        ];
    }
}
