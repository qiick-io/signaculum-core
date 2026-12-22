<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\OrganisationRoleEnum;
use App\Enums\WebhookEventEnum;
use App\Jobs\EndOrganisationMemberOidcSessionsJob;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\User;
use App\Services\Access\OrganisationOwnerAuthorizationService;
use App\Services\ErasureOrchestratorService;
use App\Services\WebhookDispatcherService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Attach a user to an organisation with the given roles.
 *
 * Side effects: queues `organisation.membership_changed` webhooks when subscribed. When the
 * organisation already requires MFA, also revokes that user's OAuth grants and queues
 * back-channel logout so a pre-membership token cannot keep refreshing without a step-up (#163).
 * Joining an organisation without MFA changes nothing about tokens.
 */
final class AddOrganisationMemberAction
{
    public function __construct(
        private readonly WebhookDispatcherService $webhookDispatcher,
        private readonly RevokeUserOidcGrantsAction $revokeUserOidcGrantsAction,
        private readonly EnsureOrganisationMembershipPrincipalAction $ensureOrganisationMembershipPrincipalAction,
    ) {}

    /**
     * The actor is required for interactive grants. Invitation acceptance and
     * system work can supply roles already authorized by the caller.
     *
     * @param  list<string>  $roles
     */
    public function execute(Organisation $organisation, User $user, array $roles, ?User $actor = null): OrganisationMembership
    {
        $membership = DB::transaction(function () use ($organisation, $user, $roles, $actor): OrganisationMembership {
            // Same lock as DeleteOrganisationAction: a request that resolved the organisation
            // before it was deleted must not add a member to it afterwards.
            if (! Organisation::query()->whereKey($organisation->getKey())->lockForUpdate()->exists()) {
                throw ValidationException::withMessages([
                    'organisation' => __('This organisation no longer exists.'),
                ]);
            }

            if ($actor !== null && in_array(OrganisationRoleEnum::Owner->value, $roles, true)) {
                app(OrganisationOwnerAuthorizationService::class)->authorize($actor, $organisation);
            }

            // The user-row lock the principal reads the account state under, taken before the
            // membership insert: that insert's foreign key takes a key-share lock on the same row,
            // and two adds for one user would each wait on the other's (a PostgreSQL deadlock).
            // The same lock, and no membership for an account being erased (#220).
            app(ErasureOrchestratorService::class)->lockLiveUser($user);

            $alreadyMember = OrganisationMembership::query()
                ->where('organisation_id', $organisation->getKey())
                ->where('user_id', $user->getKey())
                ->exists();

            if ($alreadyMember) {
                throw ValidationException::withMessages([
                    'user_id' => __('This user is already a member of the organisation.'),
                ]);
            }

            $createdMembership = OrganisationMembership::query()->create([
                'organisation_id' => $organisation->getKey(),
                'user_id' => $user->getKey(),
                'roles' => $roles,
            ]);

            $this->ensureOrganisationMembershipPrincipalAction->execute($organisation, $user);

            return $createdMembership;
        });

        activity()
            ->performedOn($organisation)
            ->useLog('organisations')
            ->event('organisation_member_added')
            ->withProperties([
                'organisation_id' => $organisation->getKey(),
                'user_id' => $user->subject,
                'roles' => $roles,
            ])
            ->log('Organisation member added');

        $this->webhookDispatcher->dispatch(WebhookEventEnum::OrganisationMembershipChanged, [
            'organisation_id' => $organisation->getKey(),
            'organisation_slug' => $organisation->slug,
            'user_id' => $user->subject,
            'action' => 'added',
            'roles' => $roles,
        ]);

        if ($organisation->is_mfa_required) {
            $this->revokeUserOidcGrantsAction->execute($user);
            EndOrganisationMemberOidcSessionsJob::dispatch((int) $user->getKey());
        }

        return $membership;
    }
}
