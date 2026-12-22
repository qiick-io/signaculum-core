<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ActivityEventEnum;
use App\Enums\WebhookEventEnum;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\OrganisationMembership;
use App\Models\Principal;
use App\Models\User;
use App\Services\Access\OrganisationOwnerAuthorizationService;
use App\Services\Access\ResourceEnrollmentService;
use App\Services\WebhookDispatcherService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Settings\Cache\SettingsGroupMemo;
use Qiick\Settings\Models\Setting;

/**
 * Offboards an organisation: deleting one is a job, never a database CASCADE (laravel-access
 * design §15.5, decision of 2026-11-23).
 *
 * In one transaction, under a lock on the organisation row (membership writes take the same
 * lock and refuse a deleted organisation, so no member can be added in between), it:
 * - revokes the members' OAuth grants and queues back-channel logout to their relying parties,
 *   as when the organisation turns MFA on, so members lose access at once;
 * - deactivates every principal of the organisation as `offboarded` (one already deactivated
 *   as `admin` keeps that reason: an administrator's decision outlives the offboarding);
 * - revokes the API keys they own;
 * - removes the memberships and pending invitations, and soft-deletes the organisation;
 * - stores one `organisation.membership_changed` webhook delivery (`removed`) per member, as for
 *   a single removal, so a failure there rolls the offboarding back and a retry sends them all.
 *
 * Principals, keys and activity rows stay as evidence; `principals.organisation_id` is
 * restrict, so the organisation row is never hard-deleted, and its slug stays taken. Deleting
 * an organisation that is already deleted does nothing.
 *
 * Side effects: the activity entries of the two member actions, `organisation_deleted` with
 * `organisation_id`; `PrincipalDeactivatedEvent` per principal, whose listener revokes their API keys
 * after commit; queues one `EndOrganisationMemberOidcSessionsJob` per member; after commit, the
 * webhooks' first-send job, and removes uploaded branding files under `branding/organisations/{id}/`.
 */
final class DeleteOrganisationAction
{
    public function __construct(
        private readonly RevokeOrganisationMemberTokensAction $revokeOrganisationMemberTokensAction,
        private readonly DispatchOrganisationMfaBackChannelLogoutAction $dispatchOrganisationMemberBackChannelLogoutAction,
        private readonly WebhookDispatcherService $webhookDispatcher,
        private readonly PrincipalDirectoryContract $principalDirectory,
        private readonly ResourceEnrollmentService $enrollment,
    ) {}

    public function execute(Organisation $organisation): void
    {
        $organisationId = (string) $organisation->getKey();
        $authenticatedUser = Auth::user();
        $actor = $authenticatedUser instanceof User ? $authenticatedUser : null;

        /** @var list<string>|null $removedMemberSubjects */
        $removedMemberSubjects = DB::transaction(function () use ($organisation, $organisationId, $actor): ?array {
            $isLive = Organisation::query()->whereKey($organisationId)->lockForUpdate()->exists();

            if (! $isLive) {
                return null;
            }

            if ($actor !== null) {
                app(OrganisationOwnerAuthorizationService::class)->authorize($actor, $organisation);
            }

            // Both read the memberships, so they run before the memberships are removed.
            $this->revokeOrganisationMemberTokensAction->execute($organisation, $actor);
            $this->dispatchOrganisationMemberBackChannelLogoutAction->execute($organisation, $actor);

            /** @var list<string> $removedMemberSubjects */
            $removedMemberSubjects = User::query()
                ->whereIn('id', OrganisationMembership::query()->where('organisation_id', $organisationId)->select('user_id'))
                ->pluck('subject')
                ->all();

            // Through the directory: principals they own follow, and PrincipalDeactivatedEvent revokes
            // their API keys after commit (RevokeDeactivatedPrincipalApiKeysListener).
            Principal::query()
                ->where('organisation_id', $organisationId)
                ->whereNull('deactivated_at')
                ->get()
                ->each(fn (Principal $principal) => $this->principalDirectory->deactivate($principal, DeactivationReasonEnum::Offboarded));

            OrganisationMembership::query()->where('organisation_id', $organisationId)
                ->eachById(fn (OrganisationMembership $membership) => $this->enrollment->removeMembership($membership));
            OrganisationMembership::query()->where('organisation_id', $organisationId)->delete();
            OrganisationInvitation::query()->where('organisation_id', $organisationId)->delete();

            $this->deleteOrganisationSettings($organisation);

            $activity = activity()
                ->performedOn($organisation)
                ->useLog('organisations')
                ->event('organisation_deleted')
                ->withProperties([
                    'organisation_id' => $organisationId,
                    'name' => $organisation->name,
                    'slug' => $organisation->slug,
                ]);

            if ($actor !== null) {
                $activity->causedBy($actor);
            }

            $activity->log('Organisation deleted');

            $organisation->delete();

            // Stored in this transaction (an outbox): the offboarding and its events commit or
            // roll back together; the first-send job is queued after commit.
            foreach ($removedMemberSubjects as $removedMemberSubject) {
                $this->webhookDispatcher->dispatch(WebhookEventEnum::OrganisationMembershipChanged, [
                    'organisation_id' => $organisationId,
                    'organisation_slug' => $organisation->slug,
                    'user_id' => $removedMemberSubject,
                    'action' => 'removed',
                    'roles' => [],
                ]);
            }

            return $removedMemberSubjects;
        });

        if ($removedMemberSubjects === null) {
            return;
        }

        foreach ([$organisation->logo_path, $organisation->logo_dark_path] as $path) {
            if (is_string($path) && $path !== '') {
                Storage::disk('local')->delete($path);
            }
        }

        Storage::disk('local')->deleteDirectory('branding/organisations/'.$organisationId);
    }

    /**
     * The settings RC has an organisation partition but no deletion API. Retain
     * the scope and count in the audit without retaining any removed values.
     */
    private function deleteOrganisationSettings(Organisation $organisation): void
    {
        $settings = Setting::query()->where('organisation_id', $organisation->getKey());
        $identities = (clone $settings)->distinct()->get(['scope', 'scope_id']);
        $deleted = $settings->delete();

        if ($deleted === 0) {
            return;
        }

        $memo = app(SettingsGroupMemo::class);

        foreach ($identities as $identity) {
            $memo->forgetScope($identity->scope, (string) $identity->getAttribute('scope_id'));
        }

        activity('settings')
            ->performedOn($organisation)
            ->event(ActivityEventEnum::OrganisationSettingsDeleted->value)
            ->withProperties(['deleted_count' => $deleted])
            ->log('Organisation settings deleted');
    }
}
