<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\OrganisationData;
use App\Models\Organisation;
use App\Models\User;

/**
 * Update an organisation's name, slug and MFA requirement.
 *
 * Side effects: activity log when `is_mfa_required` changes (keys only, never secrets). Turning
 * the requirement on revokes the members' OAuth grants (RevokeOrganisationMemberTokensAction),
 * so tokens issued without a second factor do not outlive it (#163), then queues back-channel
 * logout for every member's open OIDC sessions (#174). Create never sets MFA (default false).
 */
final class UpdateOrganisationAction
{
    public function __construct(
        private readonly RevokeOrganisationMemberTokensAction $revokeOrganisationMemberTokensAction,
        private readonly DispatchOrganisationMfaBackChannelLogoutAction $dispatchOrganisationMfaBackChannelLogoutAction,
    ) {}

    public function execute(Organisation $organisation, OrganisationData $organisationData, ?User $actor = null): Organisation
    {
        $previousIsMfaRequired = (bool) $organisation->is_mfa_required;

        $organisation->update([
            'name' => $organisationData->name,
            'slug' => $organisationData->slug,
            'is_mfa_required' => $organisationData->isMfaRequired,
        ]);

        $updateActivity = activity()
            ->performedOn($organisation)
            ->useLog('organisations')
            ->event('organisation_updated')
            ->withProperties([
                'organisation_id' => $organisation->getKey(),
                'name' => $organisation->name,
                'slug' => $organisation->slug,
                'is_mfa_required' => $organisationData->isMfaRequired,
            ]);

        if ($actor !== null) {
            $updateActivity->causedBy($actor);
        }

        $updateActivity->log('Organisation updated');

        if ($previousIsMfaRequired !== $organisationData->isMfaRequired) {
            $activity = activity()
                ->performedOn($organisation)
                ->useLog('organisations')
                ->event('organisation_mfa_requirement_updated')
                ->withProperties([
                    'organisation_id' => $organisation->getKey(),
                    'is_mfa_required' => $organisationData->isMfaRequired,
                ]);

            if ($actor !== null) {
                $activity->causedBy($actor);
            }

            $activity->log('Organisation MFA requirement updated');
        }

        if (! $previousIsMfaRequired && $organisationData->isMfaRequired) {
            $this->revokeOrganisationMemberTokensAction->execute($organisation, $actor);
            $this->dispatchOrganisationMfaBackChannelLogoutAction->execute($organisation, $actor);
        }

        return $organisation->refresh();
    }
}
