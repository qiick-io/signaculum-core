<?php

declare(strict_types=1);

namespace App\Actions;

use App\Jobs\EndOrganisationMemberOidcSessionsJob;
use App\Models\ClientSession;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\User;

/**
 * After an organisation turns MFA on (#174), or while it is being deleted (#289), queue one
 * job per member that ends their open OIDC sessions and fans out back-channel logout to
 * clients with a URI.
 *
 * Runs on the MFA false → true transition (UpdateOrganisationAction) and inside the
 * offboarding of DeleteOrganisationAction, before the memberships are removed.
 * An organisation created with the requirement has only its creator, whose sign-in is checked at
 * the next `/oauth/authorize`, so creation dispatches nothing. Owner is included. The
 * acting admin's Signaculum browser session is left alone; only RP sessions are ended.
 *
 * Side effects: queues `EndOrganisationMemberOidcSessionsJob` (never runs the fan-out
 * inside the HTTP request); writes `organisation_member_backchannel_logout_dispatched`
 * with `member_count` and `logout_token_count` (keys only).
 */
final class DispatchOrganisationMfaBackChannelLogoutAction
{
    public function execute(Organisation $organisation, ?User $actor = null): void
    {
        $members = OrganisationMembership::query()->where('organisation_id', $organisation->getKey());
        $logoutTokenCount = ClientSession::query()
            ->whereIn('user_id', (clone $members)->select('user_id'))
            ->whereNull('ended_at')
            ->whereHas(
                'client',
                fn ($clientQuery) => $clientQuery
                    ->whereNotNull('backchannel_logout_uri')
                    ->where('backchannel_logout_uri', '!=', ''),
            )
            ->count();
        $memberCount = 0;

        foreach ($members->select(['id', 'user_id'])->lazyById() as $member) {
            // The job waits for the commit: a rolled-back offboarding or MFA change must not sign anyone out.
            EndOrganisationMemberOidcSessionsJob::dispatch($member->user_id);
            $memberCount++;
        }

        $activity = activity()
            ->performedOn($organisation)
            ->useLog('organisations')
            ->event('organisation_member_backchannel_logout_dispatched')
            ->withProperties([
                'member_count' => $memberCount,
                'logout_token_count' => $logoutTokenCount,
            ]);

        if ($actor !== null) {
            $activity->causedBy($actor);
        }

        $activity->log('Organisation member back-channel logout dispatched');
    }
}
