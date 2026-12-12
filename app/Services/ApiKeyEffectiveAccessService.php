<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ApiKeyScopeEnum;
use App\Enums\PermissionEnum;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;
use Illuminate\Support\Arr;
use Qiick\Access\Data\ActorContextData;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\Laravel\AccessContext;
use Qiick\ApiKeys\ScopeData;
use Qiick\ApiKeys\ScopeSetData;

/** Describes Admin REST operations within the live principal and organisation ceiling. */
final readonly class ApiKeyEffectiveAccessService
{
    public function __construct(
        private ApiKeyAuthorizerService $authorizer,
        private ApiKeyScopeVocabularyService $vocabulary,
        private OrganisationPerimeterService $perimeter,
        private EffectivePermissionResolver $permissions,
        private InstanceAdminPresenceService $instanceAdmins,
        private AccessContext $context,
    ) {}

    /**
     * @param  list<string>  $selectedScopes
     * @return array{can: string, cannot: string}
     */
    public function preview(User $issuer, array $selectedScopes, ?string $requestedOrganisation): array
    {
        $organisationId = $this->perimeter->organisationForApiKey($issuer, $requestedOrganisation);
        $issuer = $issuer->fresh();
        $hasInstallationAccess = $issuer !== null && $organisationId === null && $this->perimeter->allowsInstallationIssuer($issuer);
        $canManageOrganisation = $issuer !== null && $organisationId !== null && $this->instanceAdmins->isActiveInstanceAdmin($issuer);
        $actor = $hasInstallationAccess || $canManageOrganisation ? $issuer : null;

        return $this->describe($actor, $selectedScopes, $hasInstallationAccess, $canManageOrganisation);
    }

    /** @return array{can: string, cannot: string} */
    public function forKey(ApiKey $key): array
    {
        $actor = $key->isActive() && $this->perimeter->allowsAdminCredential($key)
            ? $this->authorizer->liveActorFor($key)
            : null;
        $organisationId = $key->organisation_id;
        $hasInstallationAccess = $actor !== null && $organisationId === null;
        $canManageOrganisation = false;

        if ($actor !== null && $organisationId !== null) {
            $this->context->push(new ActorContextData(ActorKindEnum::ApiKey, $actor, $key->public_id));

            try {
                $canManageOrganisation = $this->perimeter->withAdminCredential(
                    $key, fn (): bool => $this->perimeter->organisations($actor, 'manage')->whereKey($organisationId)->exists(),
                );
            } finally {
                $this->context->pop();
            }
        }

        return $this->describe($actor, $key->scopes ?? [], $hasInstallationAccess, $canManageOrganisation);
    }

    /**
     * @param  list<string>  $values
     * @return array{can: string, cannot: string}
     */
    private function describe(?User $actor, array $values, bool $hasInstallationAccess, bool $canManageOrganisation): array
    {
        $granted = ScopeSetData::parseStored($values, $this->vocabulary);
        $canReachDirectory = $hasInstallationAccess || $canManageOrganisation;
        $allowed = [];
        $denied = [];

        foreach ([
            ['list and view users', ApiKeyScopeEnum::UsersRead, PermissionEnum::CanShowUsers, $canReachDirectory],
            ['create users', ApiKeyScopeEnum::UsersWrite, PermissionEnum::CanCreateUsers, $hasInstallationAccess],
            ['edit users, deactivate accounts and reset two-factor authentication', ApiKeyScopeEnum::UsersWrite, PermissionEnum::CanEditUsers, $canReachDirectory],
            ['read organisations and memberships', ApiKeyScopeEnum::OrganisationsRead, null, true],
            ['create organisations', ApiKeyScopeEnum::OrganisationsWrite, null, $hasInstallationAccess],
            ['manage organisation memberships', ApiKeyScopeEnum::OrganisationsWrite, null, $canReachDirectory],
            ['list applications', ApiKeyScopeEnum::ApplicationsRead, PermissionEnum::CanShowApplications, $hasInstallationAccess],
            ['view application details', ApiKeyScopeEnum::ApplicationsRead, PermissionEnum::CanEditApplications, $hasInstallationAccess],
            ['create applications', ApiKeyScopeEnum::ApplicationsWrite, PermissionEnum::CanCreateApplications, $hasInstallationAccess],
            ['rotate application secrets', ApiKeyScopeEnum::ApplicationsWrite, PermissionEnum::CanEditApplications, $hasInstallationAccess],
        ] as [$action, $scope, $permission, $isWithinPerimeter]) {
            $required = ScopeData::tryFromString($scope->value);
            $canAct = $actor !== null && $isWithinPerimeter && $required !== null && $granted->allows($required)
                && $this->allowsPermission($actor, $permission);

            if ($canAct) {
                $allowed[] = __($action);
            } else {
                $denied[] = __($action);
            }
        }

        $denied[] = __('manage API keys, change installation settings or impersonate users');
        $scopeNote = $hasInstallationAccess ? '' : __(' Access to existing records is limited to the key’s organisation.');

        return [
            'can' => $allowed === []
                ? __('This key has no effective access.')
                : __('This key can :actions.', ['actions' => Arr::join($allowed, ', ', __(' and '))]).$scopeNote,
            'cannot' => __('It cannot :actions.', ['actions' => Arr::join($denied, ', ', __(' or '))]),
        ];
    }

    /** Organisation operations may depend on the verified perimeter alone. */
    private function allowsPermission(User $actor, ?PermissionEnum $permission): bool
    {
        return $permission === null
            || $this->permissions->isWithinOwnerCeiling($actor, $permission->value, shouldBypassCache: true);
    }
}
