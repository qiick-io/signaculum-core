<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Models\OrganisationMembership;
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
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Data\ActorContextData;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\Groups\UserGroup;
use Qiick\Access\Laravel\AccessContext;
use Qiick\Access\Resources\SyncResourceRolesAction;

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

    /**
     * The product's role guard authorizes this write before Access syncs the platform roles.
     * Preserve every other role so Access can still reject a mixed super-admin assignment.
     */
    public function writePlatformRole(User $user, int $roleId, bool $isGranted, ?User $actor = null, bool $isProvisioning = false): void
    {
        $roleIds = $user->roles()->allRelatedIds()->map(static fn (mixed $id): int => (int) $id)->all();
        $roleIds = array_values(array_unique($isGranted ? [...$roleIds, $roleId] : array_diff($roleIds, [$roleId])));
        $team = PlatformTeamResolverService::TEAM_ID;

        $this->withRoleActor($actor, fn () => $this->provision($team, [$isProvisioning ? 'provision-role-sync' : 'role-sync'],
            fn () => app(SyncResourceRolesAction::class)->execute($user, $roleIds, $team, $isProvisioning)));
    }

    /**
     * Group authorization uses the group's boundary while the rest of the admin UI uses the platform team.
     *
     * @param  list<string>  $operations
     * @param  Closure(): void  $write
     */
    public function writeGroup(UserGroup $group, ?User $actor, array $operations, Closure $write): void
    {
        $teams = app(TeamContextContract::class);
        $previousTeam = $teams->currentId();
        try {
            $teams->switchTo($group->organisation_id);
            $this->withRoleActor($actor, fn () => $this->provision($group->organisation_id, $operations, $write));
        } finally {
            $teams->switchTo($previousTeam);
        }
    }

    /** @param Closure(): void $write */
    private function withRoleActor(?User $actor, Closure $write): void
    {
        $previousActor = $this->actors->current();
        if ($previousActor->isApiActor() || ($previousActor->user !== null
            && (! $previousActor->user instanceof User || ! $actor?->is($previousActor->user)))) {
            throw new AuthorizationException;
        }

        $context = app(AccessContext::class);
        $previousContext = $context->get();
        if ($actor !== null) {
            $context->set(new ActorContextData(ActorKindEnum::WebSession, $actor));
        }

        try {
            $write();
        } finally {
            $context->set($previousContext);
        }
    }

    public function assertDelegable(ResourceGrantData $grant): void
    {
        throw new AuthorizationException;
    }

    public function assertPrincipalActivation(Authenticatable $user, ?string $organisationId, ?string $principalPublicId): void
    {
        if (! $user instanceof User || $organisationId === null || ! OrganisationMembership::query()->useWritePdo()
            ->where('organisation_id', $organisationId)->where('user_id', $user->id)->exists()) {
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
            && ! OrganisationMembership::query()->useWritePdo()->where('organisation_id', $group->organisation_id)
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
