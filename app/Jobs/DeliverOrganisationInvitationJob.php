<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\OrganisationInvitation;
use App\Notifications\OrganisationInvitationNotification;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Notification;

/** Loads a pending invitation at delivery time without serializing its URL or models. */
final class DeliverOrganisationInvitationJob implements ShouldQueueAfterCommit
{
    use Queueable;

    /** A worker killed in mid-job, or a mail server that is briefly down, must not lose the mail. */
    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 30];

    public function __construct(public readonly int $invitationId) {}

    public function handle(): void
    {
        $invitation = OrganisationInvitation::query()->with(['organisation', 'invitedBy'])->find($this->invitationId);

        if ($invitation === null || ! $invitation->isPending() || $invitation->organisation === null
            || $invitation->delivery_encryption !== OrganisationInvitation::DELIVERY_ENCRYPTION
            || $invitation->delivery_secret === null) {
            return;
        }

        Notification::route('mail', $invitation->email)->notifyNow(new OrganisationInvitationNotification(
            $invitation->organisation->name,
            route('invitations.accept', ['token' => $invitation->delivery_secret]),
            $invitation->invitedBy?->locale,
        ));

        // A resend that happened while mail was in flight owns the new outbox value.
        OrganisationInvitation::query()->whereKey($invitation->id)->where('token_hash', $invitation->token_hash)
            ->update(['delivery_secret' => null, 'delivery_encryption' => null]);
    }
}
