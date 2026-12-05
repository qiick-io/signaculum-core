<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\FirstOwnerData;
use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\Authorization\SuperAdminGuardService;
use App\Services\SetupTokenService;
use Qiick\Access\Resources\ResourceRoleWriteContextService;
use SensitiveParameter;

/** Provisions the first instance administrator and organisation in the setup claim. */
final class CreateFirstOwnerAction
{
    public function __construct(
        private readonly SetupTokenService $setupTokens,
        private readonly CreateUserAction $createUser,
        private readonly CreateOrganizationAction $createOrganisation,
        private readonly SuperAdminGuardService $superAdminGuard,
        private readonly ResourceRoleWriteContextService $roles,
    ) {}

    public function execute(#[SensitiveParameter] FirstOwnerData $owner, #[SensitiveParameter] string $token): ?User
    {
        return $this->setupTokens->claim(function () use ($owner): User {
            $user = $this->createUser->execute($owner->firstName, $owner->lastName, $owner->email, $owner->password);
            $this->createOrganisation->execute($owner->organisation, $user);

            // A successful setup claim authorizes this system grant through the same Access guard as CLI grants.
            $this->superAdminGuard->guardRoleWrite([$user], function () use ($user): void {
                $this->roles->run($user, function () use ($user): void {
                    $user->assignRole(RoleEnum::SuperAdmin->value);
                });
            }, null, 'email');

            return $user;
        }, $token);
    }
}
