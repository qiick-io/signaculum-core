<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Organisation;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;

/**
 * Organisation membership grants resource access. Account creation can bootstrap a new boundary.
 */
final readonly class OrganisationPolicy
{
    public function __construct(private OrganisationPerimeterService $perimeter) {}

    public function viewAny(User $user): bool
    {
        return $user->is_active;
    }

    public function view(User $user, Organisation $organisation): bool
    {
        return $this->perimeter->organisations($user)->whereKey($organisation->id)->exists();
    }

    public function create(User $user): bool
    {
        return $user->is_active;
    }

    public function update(User $user, Organisation $organisation): bool
    {
        return $this->perimeter->organisations($user, 'manage')->whereKey($organisation->id)->exists();
    }

    public function delete(User $user, Organisation $organisation): bool
    {
        return $this->perimeter->organisations($user, 'delete', shouldIncludeInstance: false)
            ->whereKey($organisation->id)->exists();
    }

    public function manageMembers(User $user, Organisation $organisation): bool
    {
        return $this->update($user, $organisation);
    }
}
