<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\OrganisationRoleEnum;
use App\Jobs\DeliverOrganisationInvitationJob;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\OrganisationMembership;
use App\Models\User;
use App\Services\Access\OrganisationOwnerAuthorizationService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Create (or replace) a pending invitation and email the accept link.
 *
 * Side effects: queues {@see DeliverOrganisationInvitationJob} after commit.
 */
final class InviteOrganisationMemberAction
{
    /**
     * @param  list<string>  $roles
     */
    public function execute(Organisation $organisation, string $email, array $roles, User $invitedBy): OrganisationInvitation
    {
        $normalizedEmail = Str::lower(trim($email));

        return DB::transaction(function () use ($organisation, $normalizedEmail, $roles, $invitedBy): OrganisationInvitation {
            Organisation::query()->whereKey($organisation->getKey())->lockForUpdate()->firstOrFail();

            if (in_array(OrganisationRoleEnum::Owner->value, $roles, true)) {
                app(OrganisationOwnerAuthorizationService::class)->authorize($invitedBy, $organisation);
            }

            $existingMember = OrganisationMembership::query()
                ->where('organisation_id', $organisation->getKey())
                ->whereHas('user', fn ($query) => $query->whereRaw('lower(email) = ?', [$normalizedEmail]))
                ->exists();

            if ($existingMember) {
                throw ValidationException::withMessages([
                    'email' => __('That person is already a member of this organisation.'),
                ]);
            }

            OrganisationInvitation::query()
                ->where('organisation_id', $organisation->getKey())
                ->whereRaw('lower(email) = ?', [$normalizedEmail])
                ->whereNull('accepted_at')
                ->delete();

            $plainToken = Str::random(40);
            $ttlDays = (int) config('oidc.organisation_invitation_ttl_days', 7);

            $invitation = OrganisationInvitation::query()->create([
                'organisation_id' => $organisation->getKey(),
                'email' => $normalizedEmail,
                'roles' => $roles,
                'token_hash' => hash(OrganisationInvitation::TOKEN_HASH_ALGORITHM, $plainToken),
                'delivery_secret' => $plainToken,
                'delivery_encryption' => OrganisationInvitation::DELIVERY_ENCRYPTION,
                'invited_by_user_id' => $invitedBy->getKey(),
                'expires_at' => Date::now()->addDays($ttlDays),
            ]);

            DeliverOrganisationInvitationJob::dispatch($invitation->id);

            activity()
                ->performedOn($organisation)
                ->causedBy($invitedBy)
                ->useLog('organisations')
                ->event('organisation_invitation_created')
                ->withProperties([
                    'organisation_id' => $organisation->getKey(),
                    'invitation_id' => $invitation->public_id,
                    'email' => $normalizedEmail,
                    'roles' => $roles,
                ])
                ->log('Organisation invitation created');

            return $invitation;
        });
    }
}
