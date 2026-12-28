<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\FirstOwnerData;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Services\Access\ResourceAccessGovernanceService;
use App\Services\Authorization\SuperAdminGuardService;
use App\Services\SetupTokenService;
use SensitiveParameter;

/** Provisions the first instance administrator and organisation in the setup claim. */
final class CreateFirstOwnerAction
{
    public function __construct(
        private readonly SetupTokenService $setupTokens,
        private readonly CreateUserAction $createUser,
        private readonly CreateOrganisationAction $createOrganisation,
        private readonly SuperAdminGuardService $superAdminGuard,
        private readonly ResourceAccessGovernanceService $roles,
    ) {}

    public function execute(#[SensitiveParameter] FirstOwnerData $owner, #[SensitiveParameter] string $token): ?User
    {
        return $this->setupTokens->claim(function () use ($owner): User {
            $user = $this->createUser->execute($owner->firstName, $owner->lastName, $owner->email, $owner->password);
            $this->createOrganisation->execute($owner->organisation, $user);

            // A successful setup claim authorizes this system grant through the same Access guard as CLI grants.
            $this->superAdminGuard->guardRoleWrite([$user], function () use ($user): void {
                $role = Role::findByName(RoleEnum::SuperAdmin->value, 'web');
                $this->roles->writePlatformRole($user, (int) $role->getKey(), isGranted: true, isProvisioning: true);
            }, null, 'email');

            return $user;
        }, $token);
    }
}
