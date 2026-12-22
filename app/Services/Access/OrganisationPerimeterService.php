<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Enums\OrganisationRoleEnum;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\Principal;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Qiick\Access\Contracts\PerimeterActorResolverContract;
use Qiick\Access\Data\PerimeterActorData;
use Qiick\Access\Data\PerimeterRequestData;
use Qiick\Access\Data\ResourceCredentialWitnessData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Data\ResourceSourceData;
use Qiick\Access\Data\ResourceTypeData;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\Access\Laravel\AccessContext;
use Qiick\Access\Resources\PerimeterEvaluatorService;
use Qiick\Access\Resources\ResourceRegistryService;

/** Resolves only verified product actors and applies Access before data is counted or hydrated. */
final class OrganisationPerimeterService implements PerimeterActorResolverContract
{
    public const string RESOURCE = 'signaculum.organisation';

    public const string INSTALLATION = 'signaculum.installation';

    public const string MEMBERSHIP_SOURCE = 'signaculum.membership-role';

    public const string BOOTSTRAP_SOURCE = 'signaculum.bootstrap';

    public const string PLATFORM_AUDIENCE = 'signaculum.platform';

    private ?PerimeterActorData $actor = null;

    private ?ApiKey $credential = null;

    /** @var array<int, bool> Web grant verdicts for the actors checked in this request. */
    private array $webInstallationAccess = [];

    /** @var array<int, Builder<Organisation>> Live query templates for the web directory. */
    private array $directoryOrganisationsByActorId = [];

    public function __construct(private readonly EffectivePermissionResolver $permissions) {}

    public static function registry(): ResourceRegistryService
    {
        return new ResourceRegistryService([
            new ResourceTypeData(self::RESOURCE, 'organisations', 'id', 'id', ['read', 'manage', 'delete'], bundles: [
                'member@1' => ['read'],
                'admin@1' => ['read', 'manage'],
                'owner@1' => ['read', 'manage', 'delete'],
            ]),
            new ResourceTypeData(self::INSTALLATION, 'resource_grant_registry', 'id', null, ['administer', 'api']),
        ], sources: [
            self::MEMBERSHIP_SOURCE => new ResourceSourceData('organisation_membership_access', principalColumn: 'principal_id'),
            self::BOOTSTRAP_SOURCE => new ResourceSourceData,
        ], audiences: [self::PLATFORM_AUDIENCE]);
    }

    public function resolve(PerimeterRequestData $request): ?PerimeterActorData
    {
        return $this->actor;
    }

    public function hasInstanceAccess(User $actor): bool
    {
        $context = AccessContext::current();

        if ($context?->isApiActor()) {
            return $context->user instanceof User && $actor->is($context->user)
                && $this->credential !== null && $this->credential->organisation_id === null
                && $this->allowsAdminCredential($this->credential);
        }

        if (! $actor->is_active || ! $this->permissions->isActorSuperAdmin($actor)) {
            return false;
        }

        return $this->webInstallationAccess[$actor->id] ??= $this->hasInstallationGrant();
    }

    /** Checks the issuer as a user before authentication binds the API actor. */
    public function allowsInstallationIssuer(User $issuer): bool
    {
        if (! $issuer->is_active || $issuer->trashed()) {
            return false;
        }

        $this->permissions->forget($issuer);

        return $this->permissions->isSuperAdmin($issuer) && $this->hasInstallationGrant();
    }

    private function hasInstallationGrant(): bool
    {
        $principal = Principal::query()->useWritePdo()->where('type', 'instance_service')->whereNull('organisation_id')->value('id');

        return is_string($principal) && $this->evaluate(
            new PerimeterActorData($principal, null, 'web', audiences: [self::PLATFORM_AUDIENCE]),
            fn (): bool => app(PerimeterEvaluatorService::class)->allows($this->request(self::INSTALLATION, 'administer', null), 1),
        );
    }

    public function allowsAdminCredential(ApiKey $key): bool
    {
        $actor = $this->credentialActor($key);

        if ($actor === null) {
            return false;
        }

        $boundary = $key->organisation_id;
        $request = $boundary === null
            ? $this->request(self::INSTALLATION, 'api', null)
            : $this->request(self::RESOURCE, 'read', $boundary);

        return $this->evaluate($actor, fn (): bool => app(PerimeterEvaluatorService::class)->allows($request, $boundary ?? 1));
    }

    /**
     * @template Result
     *
     * @param  Closure(): Result  $request
     * @return Result
     */
    public function withAdminCredential(ApiKey $key, Closure $request): mixed
    {
        $previousCredential = $this->credential;
        $this->credential = $key;

        try {
            return $request();
        } finally {
            $this->credential = $previousCredential;
        }
    }

    /**
     * Resolve the installation or single manageable organisation chosen by an issuer.
     * Preview and create use the same boundary, including the implicit single choice.
     */
    public function organisationForApiKey(User $issuer, ?string $requestedOrganisation): ?string
    {
        if ($requestedOrganisation === null && $this->hasInstanceAccess($issuer)) {
            return null;
        }

        $organisations = $this->organisations($issuer, 'manage', shouldIncludeInstance: false);
        $boundaries = ($requestedOrganisation === null ? $organisations : $organisations->whereKey($requestedOrganisation))
            ->limit(2)->pluck('id');
        $organisationId = $boundaries->first();

        if ($boundaries->count() !== 1 || ! is_string($organisationId)) {
            throw ValidationException::withMessages([
                'organisation_id' => __('Select an organisation you manage.'),
            ]);
        }

        return $organisationId;
    }

    private function credentialActor(ApiKey $key): ?PerimeterActorData
    {
        if ($key->ceiling_principal_id === null) {
            return null;
        }

        return new PerimeterActorData(
            $key->owner_principal_id,
            $key->organisation_id,
            'web',
            $key->ceiling_principal_id,
            isCredential: true,
            isDelegated: $key->organisation_id !== null,
            localCredential: new ResourceCredentialWitnessData(
                'api_keys', $key->public_id, $key->ceiling_version,
                organisationColumn: $key->organisation_id === null ? null : 'organisation_id',
            ),
        );
    }

    /** @return Builder<Organisation> */
    public function organisations(User $actor, string $action = 'read', bool $shouldIncludeInstance = true): Builder
    {
        $organisations = Organisation::query()->useWritePdo();

        if ($shouldIncludeInstance && $this->hasInstanceAccess($actor)) {
            return $organisations;
        }

        if (! $actor->is_active) {
            return $organisations->whereRaw('1 = 0');
        }

        if (AccessContext::current()?->isApiActor()) {
            $credential = $this->credential;
            $credentialActor = $credential === null ? null : $this->credentialActor($credential);
            $boundary = $credentialActor?->organisationId;

            if ($credentialActor === null || $boundary === null || $credential->owner_id !== $actor->id) {
                return $organisations->whereRaw('1 = 0');
            }

            return $organisations->whereIn('organisations.id', $this->authorisedRecords($credentialActor, $boundary, $action));
        }

        // Each candidate boundary has its own live grant witness. The ORs stay inside one
        // predicate, so caller search and pagination cannot widen the authorized relation.
        $principals = $actor->principals()->useWritePdo()->where('type', 'user')->whereNotNull('organisation_id')
            ->whereIn('organisation_id', OrganisationMembership::query()->where('user_id', $actor->id)->select('organisation_id'))
            ->get(['id', 'organisation_id']);

        return $organisations->where(function (Builder $allowed) use ($principals, $action): void {
            $allowed->whereRaw('1 = 0');

            foreach ($principals as $principal) {
                $boundary = $principal->organisation_id;

                if ($boundary === null) {
                    continue;
                }

                $allowed->orWhereIn('organisations.id', $this->authorisedRecords(
                    new PerimeterActorData($principal->id, $boundary, 'web'), $boundary, $action,
                ));
            }
        });
    }

    /** @return Builder<User> */
    public function visibleUsers(User $actor, string $action = 'read'): Builder
    {
        $users = User::query()->useWritePdo();

        if ($this->hasInstanceAccess($actor)) {
            return $users;
        }

        return $this->usersInOrganisations($users, $this->organisations($actor, $action)->select('organisations.id'));
    }

    /** @return Builder<User> */
    public function webDirectoryUsers(User $actor): Builder
    {
        $users = User::query()->useWritePdo()->select('users.*');

        if ($this->hasInstanceAccess($actor)) {
            return $users->selectRaw('0 as directory_has_unmanaged_membership');
        }

        // Both the list and the row's capability use the same live SQL constraint.
        // Cache its construction only. Each query still checks every grant witness.
        $users = $this->usersInOrganisations($users, $this->directoryOrganisations($actor));

        return $users->withExists([
            'organisationMemberships as directory_has_unmanaged_membership' => fn (Builder $memberships) => $this
                ->outsideManagement($memberships, $actor, $this->directoryOrganisations($actor)),
        ]);
    }

    /** @return Builder<Organisation> */
    private function directoryOrganisations(User $actor): Builder
    {
        return clone ($this->directoryOrganisationsByActorId[$actor->id] ??= $this->organisations($actor, 'manage', shouldIncludeInstance: false)
            ->select('organisations.id'));
    }

    /**
     * @param  Builder<User>  $users
     * @param  Builder<Organisation>  $organisations
     * @return Builder<User>
     */
    private function usersInOrganisations(Builder $users, Builder $organisations): Builder
    {
        return $users->whereIn('users.id', OrganisationMembership::query()
            ->whereIn('organisation_id', $organisations)
            ->select('user_id'));
    }

    public function canManageUser(User $actor, User $target): bool
    {
        if ($this->hasInstanceAccess($actor)) {
            return true;
        }

        $targetMemberships = OrganisationMembership::query()->where('user_id', $target->id)->selectRaw('1');
        $managedOrganisations = $this->organisations($actor, 'manage')->select('organisations.id');

        // Password, profile, activation and sessions belong to the whole account.
        return User::query()->useWritePdo()->whereKey($target->id)
            ->whereExists((clone $targetMemberships)->whereIn('organisation_id', $managedOrganisations))
            ->whereNotExists($this->outsideManagement($targetMemberships, $actor, $managedOrganisations))
            ->exists();
    }

    /**
     * Rank is local to each organisation. Apply it in SQL to share the same rule
     * between projected directory capabilities and single-account authorization.
     *
     * @param  Builder<OrganisationMembership>  $memberships
     * @param  Builder<Organisation>  $managedOrganisations
     * @return Builder<OrganisationMembership>
     */
    private function outsideManagement(Builder $memberships, User $actor, Builder $managedOrganisations): Builder
    {
        $actorMembership = OrganisationMembership::query()->from('organisation_user as actor_membership')
            ->where('actor_membership.user_id', $actor->id)
            ->whereColumn('actor_membership.organisation_id', 'organisation_user.organisation_id');
        $owner = OrganisationRoleEnum::Owner->value;
        $admin = OrganisationRoleEnum::Admin->value;

        return $memberships->where(function (Builder $outside) use ($managedOrganisations, $actorMembership, $owner, $admin): void {
            $outside->whereNotIn('organisation_user.organisation_id', $managedOrganisations)
                ->orWhere(fn (Builder $higher) => $higher
                    ->whereJsonContains('organisation_user.roles', $owner)
                    ->whereNotExists((clone $actorMembership)->whereJsonContains('actor_membership.roles', $owner)))
                ->orWhere(fn (Builder $higher) => $higher
                    ->whereJsonContains('organisation_user.roles', $admin)
                    ->whereNotExists((clone $actorMembership)->where(fn (Builder $equalOrHigher) => $equalOrHigher
                        ->whereJsonContains('actor_membership.roles', $admin)
                        ->orWhereJsonContains('actor_membership.roles', $owner))));
        });
    }

    private function authorisedRecords(PerimeterActorData $actor, string $boundary, string $action): \Illuminate\Database\Query\Builder
    {
        return $this->evaluate(
            $actor,
            fn () => app(PerimeterEvaluatorService::class)->constraintFor($this->request(self::RESOURCE, $action, $boundary))
                ->query()->select('access_authorized.record_key'),
        );
    }

    private function request(string $resource, string $action, ?string $boundary): PerimeterRequestData
    {
        return new PerimeterRequestData($resource, $action, $boundary, new ResourceScopeData('boundary'));
    }

    /**
     * @template Result
     *
     * @param  Closure(): Result  $evaluate
     * @return Result
     */
    private function evaluate(PerimeterActorData $actor, Closure $evaluate): mixed
    {
        $previousActor = $this->actor;
        $this->actor = $actor;

        try {
            return $evaluate();
        } finally {
            $this->actor = $previousActor;
        }
    }
}
