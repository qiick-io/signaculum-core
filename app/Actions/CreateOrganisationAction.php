<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\OrganisationData;
use App\Enums\OrganisationRoleEnum;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Create an organisation and attach the creating user as the first owner.
 *
 * Side effects: activity log `organisation_created` with `organisation_id`.
 */
final class CreateOrganisationAction
{
    public function __construct(
        private readonly EnsureOrganisationMembershipPrincipalAction $ensureOrganisationMembershipPrincipalAction,
    ) {}

    public function execute(OrganisationData $organisationData, User $creator): Organisation
    {
        return DB::transaction(function () use ($organisationData, $creator): Organisation {
            // The user-row lock taken before the owner membership insert, as in
            // AddOrganisationMemberAction: the insert's foreign key takes a key-share lock on the
            // same row, and two creations by one user would each wait on the other's.
            User::query()->whereKey($creator->getKey())->lockForUpdate()->first();

            $organisation = Organisation::query()->create([
                'name' => $organisationData->name,
                'slug' => $organisationData->slug,
                'is_mfa_required' => $organisationData->isMfaRequired,
            ]);

            OrganisationMembership::query()->create([
                'organisation_id' => $organisation->getKey(),
                'user_id' => $creator->getKey(),
                'roles' => [OrganisationRoleEnum::Owner->value],
            ]);

            $this->ensureOrganisationMembershipPrincipalAction->execute($organisation, $creator);

            activity()
                ->performedOn($organisation)
                ->causedBy($creator)
                ->useLog('organisations')
                ->event('organisation_created')
                ->withProperties([
                    'organisation_id' => $organisation->getKey(),
                    'name' => $organisation->name,
                    'slug' => $organisation->slug,
                ])
                ->log('Organisation created');

            return $organisation->fresh(['memberships.user']) ?? $organisation;
        });
    }
}
