<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Models\OrganizationMembership;
use App\Models\User;
use Closure;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Qiick\Access\Contracts\ActorResolverContract;
use Qiick\Access\Contracts\ResourceGrantGovernanceContract;
use Qiick\Access\Contracts\ResourceRoleDelegationContract;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Groups\UserGroup;
use Qiick\Access\Principals\Principal;

/** Authorizes only grant writes enclosed by Signaculum's transactional enrollment actions. */
final class ResourceAccessGovernanceService implements ResourceGrantGovernanceContract, ResourceRoleDelegationContract
{
    /** @var list<array{boundary: ?string, operations: list<string>}> */
    private array $provisioning = [];

    public function __construct(private readonly ActorResolverContract $actors) {}

    /**
     * @template Result
     *
     * @param  list<string>  $operations
     * @param  Closure(): Result  $write
     * @return Result
     */
    public function provision(?string $boundary, array $operations, Closure $write): mixed
    {
        $this->provisioning[] = ['boundary' => $boundary, 'operations' => $operations];

        try {
            return $write();
        } finally {
            array_pop($this->provisioning);
        }
    }

    public function authorize(?string $organisationId, string $operation): int|string|null
    {
        $scope = end($this->provisioning);

        if ($scope === false || $scope['boundary'] !== $organisationId || ! in_array($operation, $scope['operations'], true)) {
            throw new AuthorizationException;
        }

        return $this->actors->current()->user?->getAuthIdentifier();
    }

    public function assertDelegable(ResourceGrantData $grant): void
    {
        throw new AuthorizationException;
    }

    public function assertPrincipalActivation(Authenticatable $user, ?string $organisationId, ?Principal $principal): void
    {
        if (! $user instanceof User || $organisationId === null || ! OrganizationMembership::query()->useWritePdo()
            ->where('organization_id', $organisationId)->where('user_id', $user->id)->exists()) {
            throw new AuthorizationException;
        }
    }

    public function assertRoleChange(Model&Authenticatable $subject, array $roleIds, ?string $organisationId): void
    {
        if (! $subject instanceof User || $organisationId !== PlatformTeamResolverService::TEAM_ID) {
            throw new AuthorizationException;
        }
    }

    public function assertGroupChange(UserGroup $group, string $operation, ?Authenticatable $member, array $roleIds, ?DateTimeImmutable $startsAt, ?DateTimeImmutable $expiresAt): void
    {
        if ($member !== null && (! $member instanceof User || ($group->organisation_id !== null
            && ! OrganizationMembership::query()->useWritePdo()->where('organization_id', $group->organisation_id)
                ->where('user_id', $member->id)->exists()))) {
            throw new AuthorizationException;
        }
    }

    public function record(Connection $database, string $operation, ?array $before, ?array $after): void
    {
        $actor = $this->actors->current()->user;
        $activity = activity('access')->event($operation)->withProperties(array_filter([
            'organisation_id' => $after['organisation_id'] ?? $before['organisation_id'] ?? null,
            'public_id' => $after['public_id'] ?? $before['public_id'] ?? null,
            'resource_type' => $after['resource_type'] ?? $before['resource_type'] ?? null,
            'reason' => $after['reason'] ?? null,
        ]));

        if ($actor instanceof User) {
            $activity->causedBy($actor);
        }

        $activity->log('Resource access changed');
    }
}
