<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Models\ApiKey;
use App\Models\OrganisationMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Access\Enums\GrantEffectEnum;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Principals\Principal;
use Qiick\Access\Resources\ResourceRegistryService;
use Qiick\Access\Resources\WriteResourceGrantAction;

/** Projects the authoritative membership into one complete and live Access grant. */
final readonly class ResourceEnrollmentService
{
    public function __construct(
        private PrincipalDirectoryContract $principals,
        private ResourceAccessGovernanceService $governance,
        private WriteResourceGrantAction $grants,
    ) {}

    /** Synchronizes under the organisation and user locks held by the membership writer. */
    public function synchroniseMembership(OrganisationMembership $membership, User $user): Principal
    {
        return $this->governance->provision($membership->organisation_id, ['provision-principal-activation', 'provision-create', 'revoke'], function () use ($membership, $user): Principal {
            $principal = $this->principals->forMember($user, $membership->organisation_id, isProvisioning: true);

            $principal->forceFill([
                'source' => 'membership',
                'external_id' => $membership->public_id,
            ])->save();

            $this->retireMembershipGrants($membership, $membership->access_revision);

            if (! $user->is_active) {
                if ($principal->deactivated_at === null) {
                    $this->principals->deactivate($principal, DeactivationReasonEnum::Admin);
                }

                return $principal;
            }

            if ($principal->deactivated_at !== null) {
                return $principal;
            }

            $this->grants->create(new ResourceGrantData(
                GrantSubjectEnum::Principal,
                $principal->id,
                $membership->organisation_id,
                OrganisationPerimeterService::RESOURCE,
                new ResourceScopeData('boundary'),
                $membership->accessBundle(),
                GrantEffectEnum::Allow,
                bundleVersion: 1,
                source: OrganisationPerimeterService::MEMBERSHIP_SOURCE,
                sourcePublicId: $membership->public_id,
                sourceSlot: $membership->accessSlot(),
                sourceRevision: $membership->access_revision,
            ), isProvisioning: true);

            return $principal;
        });
    }

    /** Remove the grant path as part of the same transaction that removes its source. */
    public function removeMembership(OrganisationMembership $membership): void
    {
        $this->governance->provision($membership->organisation_id, ['revoke'],
            fn () => $this->retireMembershipGrants($membership));
    }

    private function retireMembershipGrants(OrganisationMembership $membership, ?int $keepRevision = null): void
    {
        $grants = DB::table('resource_grants')->useWritePdo()
            ->where('organisation_id', $membership->organisation_id)
            ->where('source', OrganisationPerimeterService::MEMBERSHIP_SOURCE)
            ->where('source_public_id', $membership->public_id)
            ->whereNull('revoked_at');

        if ($keepRevision !== null) {
            $grants->where('source_revision', '!=', $keepRevision);
        }

        foreach ($grants->pluck('public_id') as $publicId) {
            $this->grants->revoke($publicId, $membership->organisation_id, 'membership-changed');
        }
    }

    public function bindCredentialCeiling(ApiKey $key, Principal $owner): void
    {
        $this->governance->provision($owner->organisation_id, ['provision-create'], function () use ($key, $owner): void {
            $ceiling = $this->principals->createService('ceiling', $owner->organisation_id, 'Admin API key ceiling', $owner);
            $this->grants->create(new ResourceGrantData(
                GrantSubjectEnum::Principal,
                $ceiling->id,
                $owner->organisation_id,
                ResourceRegistryService::OWNER_EQUIVALENT,
                new ResourceScopeData('boundary'),
                ResourceRegistryService::FOLLOW_OWNER,
                GrantEffectEnum::Allow,
            ), isProvisioning: true);

            $key->forceFill(['ceiling_principal_id' => $ceiling->id])->save();
        });
    }
}
