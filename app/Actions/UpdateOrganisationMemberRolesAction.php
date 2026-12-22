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
use App\Services\WebhookDispatcherService;
use Illuminate\Support\Facades\DB;

/**
 * Replace a member's roles. Refuses to remove the last owner.
 *
 * Side effects: queues `organisation.membership_changed` webhooks when subscribed.
 */
final class UpdateOrganisationMemberRolesAction
{
    public function __construct(
        private readonly WebhookDispatcherService $webhookDispatcher,
        private readonly EnsureOrganisationMembershipPrincipalAction $ensurePrincipal,
    ) {}

    /**
     * Interactive writes pass the actor to check the owner boundary under the lock.
     *
     * @param  list<string>  $roles
     */
    public function execute(Organisation $organisation, User $member, array $roles, ?User $actor = null): OrganisationMembership
    {
        $membership = DB::transaction(function () use ($organisation, $member, $roles, $actor): OrganisationMembership {
            Organisation::query()->whereKey($organisation->id)->lockForUpdate()->firstOrFail();
            $membership = OrganisationMembership::query()
                ->where('organisation_id', $organisation->getKey())
                ->where('user_id', $member->getKey())
                ->firstOrFail();

            $hadOwner = $membership->hasRole(OrganisationRoleEnum::Owner);
            $willHaveOwner = in_array(OrganisationRoleEnum::Owner->value, $roles, true);

            if ($actor !== null && ($hadOwner || $willHaveOwner)) {
                app(OrganisationOwnerAuthorizationService::class)->authorize($actor, $organisation);
            }

            if ($hadOwner && ! $willHaveOwner) {
                $otherOwners = OrganisationMembership::query()
                    ->where('organisation_id', $organisation->getKey())
                    ->where('user_id', '!=', $member->getKey())
                    ->get()
                    ->filter(fn (OrganisationMembership $other): bool => $other->hasRole(OrganisationRoleEnum::Owner));

                if ($otherOwners->isEmpty()) {
                    throw new LastOrganisationOwnerException;
                }
            }

            $membership->roles = $roles;
            $membership->access_revision++;
            $membership->save();
            $this->ensurePrincipal->execute($organisation, $member);

            return $membership->refresh();
        });

        activity()
            ->performedOn($organisation)
            ->useLog('organisations')
            ->event('organisation_member_roles_updated')
            ->withProperties([
                'organisation_id' => $organisation->getKey(),
                'user_id' => $member->subject,
                'roles' => $roles,
            ])
            ->log('Organisation member roles updated');

        $this->webhookDispatcher->dispatch(WebhookEventEnum::OrganisationMembershipChanged, [
            'organisation_id' => $organisation->getKey(),
            'organisation_slug' => $organisation->slug,
            'user_id' => $member->subject,
            'action' => 'roles_updated',
            'roles' => $roles,
        ]);

        return $membership;
    }
}
