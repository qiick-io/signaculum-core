<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Organization;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;

/**
 * Organisation membership grants resource access. Account creation can bootstrap a new boundary.
 */
final readonly class OrganizationPolicy
{
    public function __construct(private OrganisationPerimeterService $perimeter) {}

    public function viewAny(User $user): bool
    {
        return $user->is_active;
    }

    public function view(User $user, Organization $organization): bool
    {
        return $this->perimeter->organisations($user)->whereKey($organization->id)->exists();
    }

    public function create(User $user): bool
    {
        return $user->is_active;
    }

    public function update(User $user, Organization $organization): bool
    {
        return $this->perimeter->organisations($user, 'manage')->whereKey($organization->id)->exists();
    }

    public function delete(User $user, Organization $organization): bool
    {
        return $this->perimeter->organisations($user, 'delete')->whereKey($organization->id)->exists();
    }

    public function manageMembers(User $user, Organization $organization): bool
    {
        return $this->update($user, $organization);
    }
}
