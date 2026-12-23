<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\OrganisationRoleEnum;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Accept a pending invitation for the signed-in user whose email matches.
 */
final class AcceptOrganisationInvitationAction
{
    public function __construct(
        private readonly AddOrganisationMemberAction $addOrganisationMemberAction,
    ) {}

    public function execute(string $plainToken, User $user): OrganisationInvitation
    {
        return DB::transaction(function () use ($plainToken, $user): OrganisationInvitation {
            // Lock the organisation before the invitation: DeleteOrganisationAction locks the
            // organisation, then deletes its invitations, so the opposite order could deadlock.
            $organisationId = OrganisationInvitation::query()->forToken($plainToken)->value('organisation_id');

            if ($organisationId !== null) {
                Organisation::query()->whereKey($organisationId)->lockForUpdate()->exists();
            }

            $invitation = OrganisationInvitation::query()
                ->with(['organisation', 'invitedBy'])
                ->forToken($plainToken)
                ->lockForUpdate()
                ->first();

            if ($invitation === null || $invitation->accepted_at !== null) {
                throw ValidationException::withMessages([
                    'token' => __('This invitation is invalid or has already been used.'),
                ]);
            }

            if ($invitation->expires_at->lte(Date::now())) {
                throw ValidationException::withMessages([
                    'token' => __('This invitation has expired.'),
                ]);
            }

            if (Str::lower((string) $user->email) !== Str::lower($invitation->email)) {
                throw ValidationException::withMessages([
                    'token' => __('Sign in with the invited email address to accept this invitation.'),
                ]);
            }

            $organisation = $invitation->organisation;

            if ($organisation === null) {
                throw ValidationException::withMessages([
                    'token' => __('This invitation is invalid or has already been used.'),
                ]);
            }

            // Pending invitations retain the roles originally authorized. An owner
            // grant still needs a current owner when the invitation is redeemed.
            if (in_array(OrganisationRoleEnum::Owner->value, $invitation->roles, true)
                && ($invitation->invitedBy === null || Gate::forUser($invitation->invitedBy)->denies('delete', $organisation))) {
                throw ValidationException::withMessages([
                    'token' => __('This invitation is invalid or has already been used.'),
                ]);
            }

            $this->addOrganisationMemberAction->execute(
                $organisation,
                $user,
                $invitation->roles,
            );

            $invitation->forceFill(['accepted_at' => Date::now(), 'accepted_by_user_id' => $user->getKey(), 'delivery_secret' => null, 'delivery_encryption' => null])->save();

            // Erasure finds the invitations of an account by this entry, also once the organisation
            // and its invitations are deleted.
            activity()
                ->performedOn($organisation)
                ->causedBy($user)
                ->useLog('organisations')
                ->event('organisation_invitation_accepted')
                ->withProperties([
                    'organisation_id' => $organisation->getKey(),
                    'invitation_id' => $invitation->public_id,
                    'user_id' => $user->subject,
                ])
                ->log('Organisation invitation accepted');

            return $invitation->fresh(['organisation']) ?? $invitation;
        });
    }
}
