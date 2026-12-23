<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\OrganisationRoleEnum;
use App\Jobs\DeliverOrganisationInvitationJob;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\User;
use App\Services\Access\OrganisationOwnerAuthorizationService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Rotate the invitation token, extend expiry, and re-send the email.
 *
 * Side effects: queues {@see DeliverOrganisationInvitationJob}.
 */
final class ResendOrganisationInvitationAction
{
    public function execute(
        Organisation $organisation,
        OrganisationInvitation $invitation,
        User $invitedBy,
    ): OrganisationInvitation {
        if ($invitation->organisation_id !== $organisation->getKey()) {
            throw ValidationException::withMessages([
                'invitation' => __('This invitation does not belong to the organisation.'),
            ]);
        }

        if ($invitation->accepted_at !== null) {
            throw ValidationException::withMessages([
                'invitation' => __('An accepted invitation cannot be resent.'),
            ]);
        }

        if (in_array(OrganisationRoleEnum::Owner->value, $invitation->roles, true)) {
            app(OrganisationOwnerAuthorizationService::class)->authorize($invitedBy, $organisation);
        }

        $plainToken = Str::random(40);
        $ttlDays = (int) config('oidc.organisation_invitation_ttl_days', 7);

        $invitation->forceFill([
            'token_hash' => hash(OrganisationInvitation::TOKEN_HASH_ALGORITHM, $plainToken),
            'hash_algorithm' => OrganisationInvitation::TOKEN_HASH_ALGORITHM,
            'schema_version' => OrganisationInvitation::TOKEN_SCHEMA_VERSION,
            'delivery_secret' => $plainToken,
            'delivery_encryption' => OrganisationInvitation::DELIVERY_ENCRYPTION,
            'invited_by_user_id' => $invitedBy->getKey(),
            'expires_at' => Date::now()->addDays($ttlDays),
        ])->save();

        DeliverOrganisationInvitationJob::dispatch($invitation->id);

        activity()
            ->performedOn($organisation)
            ->causedBy($invitedBy)
            ->useLog('organisations')
            ->event('organisation_invitation_resent')
            ->withProperties([
                'organisation_id' => $organisation->getKey(),
                'invitation_id' => $invitation->public_id,
                'email' => $invitation->email,
            ])
            ->log('Organisation invitation resent');

        return $invitation;
    }
}
