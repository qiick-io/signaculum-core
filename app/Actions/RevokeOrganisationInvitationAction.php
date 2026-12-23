<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use Illuminate\Validation\ValidationException;

/**
 * Delete a pending organisation invitation (revoke).
 */
final class RevokeOrganisationInvitationAction
{
    public function execute(Organisation $organisation, OrganisationInvitation $invitation): void
    {
        if ($invitation->organisation_id !== $organisation->getKey()) {
            throw ValidationException::withMessages([
                'invitation' => __('This invitation does not belong to the organisation.'),
            ]);
        }

        if ($invitation->accepted_at !== null) {
            throw ValidationException::withMessages([
                'invitation' => __('An accepted invitation cannot be revoked.'),
            ]);
        }

        activity()
            ->performedOn($organisation)
            ->useLog('organisations')
            ->event('organisation_invitation_revoked')
            ->withProperties([
                'organisation_id' => $organisation->getKey(),
                'invitation_id' => $invitation->public_id,
                'email' => $invitation->email,
            ])
            ->log('Organisation invitation revoked');

        $invitation->delete();
    }
}
