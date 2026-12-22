<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\OrganisationRoleEnum;
use App\Enums\WebhookEventEnum;
use App\Exceptions\LastOrganisationOwnerException;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\User;
use App\Services\Access\OrganisationOwnerAuthorizationService;
use App\Services\Access\ResourceEnrollmentService;
use App\Services\WebhookDispatcherService;
use Illuminate\Support\Facades\DB;

/**
 * Remove a member from an organisation. Refuses to remove the last owner.
 *
 * Side effects: queues `organisation.membership_changed` webhooks when subscribed.
 */
final class RemoveOrganisationMemberAction
{
    public function __construct(
        private readonly WebhookDispatcherService $webhookDispatcher,
        private readonly DeactivateOrganisationMembershipPrincipalAction $deactivateOrganisationMembershipPrincipalAction,
        private readonly ResourceEnrollmentService $enrollment,
    ) {}

    /** Interactive writes pass the actor to check the owner boundary under the lock. */
    public function execute(Organisation $organisation, User $member, ?User $actor = null): void
    {
        DB::transaction(function () use ($organisation, $member, $actor): void {
            Organisation::query()->whereKey($organisation->id)->lockForUpdate()->firstOrFail();
            User::query()->whereKey($member->id)->lockForUpdate()->firstOrFail();
            $membership = OrganisationMembership::query()
                ->where('organisation_id', $organisation->getKey())
                ->where('user_id', $member->getKey())
                ->firstOrFail();

            if ($membership->hasRole(OrganisationRoleEnum::Owner)) {
                if ($actor !== null) {
                    app(OrganisationOwnerAuthorizationService::class)->authorize($actor, $organisation);
                }

                $otherOwners = OrganisationMembership::query()
                    ->where('organisation_id', $organisation->getKey())
                    ->where('user_id', '!=', $member->getKey())
                    ->get()
                    ->filter(fn (OrganisationMembership $other): bool => $other->hasRole(OrganisationRoleEnum::Owner));

                if ($otherOwners->isEmpty()) {
                    throw new LastOrganisationOwnerException;
                }
            }

            $this->enrollment->removeMembership($membership);
            $membership->delete();
            $this->deactivateOrganisationMembershipPrincipalAction->execute($organisation, $member);
        });

        activity()
            ->performedOn($organisation)
            ->useLog('organisations')
            ->event('organisation_member_removed')
            ->withProperties([
                'organisation_id' => $organisation->getKey(),
                'user_id' => $member->subject,
            ])
            ->log('Organisation member removed');

        $this->webhookDispatcher->dispatch(WebhookEventEnum::OrganisationMembershipChanged, [
            'organisation_id' => $organisation->getKey(),
            'organisation_slug' => $organisation->slug,
            'user_id' => $member->subject,
            'action' => 'removed',
            'roles' => [],
        ]);
    }
}
