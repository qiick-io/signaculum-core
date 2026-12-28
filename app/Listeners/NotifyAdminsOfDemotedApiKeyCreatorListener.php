<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Actions\DeleteUserAction;
use App\Enums\InstanceAdminDemotionReasonEnum;
use App\Enums\PrincipalTypeEnum;
use App\Events\ApiKeyCreatorDeletedEvent;
use App\Events\InstanceAdminDemotedEvent;
use App\Models\ApiKey;
use App\Models\User;
use App\Notifications\ApiKeyCreatorDemotedNotification;
use App\Services\InstanceAdminPresenceService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Qiick\ApiKeys\Enums\ApiKeyRevocationReasonEnum;

/**
 * Tells the remaining instance admins about the Admin API keys of a creator who no longer
 * answers for them, so such a key does not go unnoticed (decision 2026-11-22).
 *
 * - Demotion and group changes deny authentication. Deactivation revokes the keys.
 *   The mail names each affected, unexpired key and links to the console for review.
 * - Deletion revokes the creator's keys ({@see DeleteUserAction}): the mail names every key the
 *   deletion revoked, whether or not the creator was still an admin. The demotion a deletion
 *   may also raise sends nothing, so no key is announced twice.
 *
 * Side effects: queues one ApiKeyCreatorDemotedNotification per key and per other active
 * instance admin. Nothing when no key is affected.
 */
final class NotifyAdminsOfDemotedApiKeyCreatorListener
{
    public function __construct(
        private readonly InstanceAdminPresenceService $instanceAdminPresenceService,
    ) {}

    public function handle(InstanceAdminDemotedEvent|ApiKeyCreatorDeletedEvent $event): void
    {
        $creator = User::withTrashed()
            ->where('subject', $event instanceof ApiKeyCreatorDeletedEvent ? $event->creatorSubject : $event->userSubject)
            ->first();

        if ($creator === null) {
            return;
        }

        if ($event instanceof ApiKeyCreatorDeletedEvent) {
            $revokedKeys = ApiKey::query()->whereIn('public_id', $event->revokedApiKeyPublicIds)
                ->whereNull('organisation_id')->orderBy('id')->get();
            $this->notifyOtherAdmins($creator, $revokedKeys, isRevoked: true);

            return;
        }

        if ($event->reason === InstanceAdminDemotionReasonEnum::Deleted) {
            return;
        }

        $isCreatorDeactivated = $event->reason === InstanceAdminDemotionReasonEnum::Deactivated;
        $this->notifyOtherAdmins($creator, $this->affectedInstallationKeys($creator, $event), $isCreatorDeactivated, $isCreatorDeactivated);
    }

    /**
     * @param  Collection<int, ApiKey>  $apiKeys
     */
    private function notifyOtherAdmins(User $creator, Collection $apiKeys, bool $isRevoked, bool $isCreatorDeactivated = false): void
    {
        if ($apiKeys->isEmpty()) {
            return;
        }

        // Never the email (it would sit in the queued payload and in mailboxes): a demoted creator
        // by name and public subject, a deleted one (being erased, #220) by the subject only.
        $creatorLabel = $isRevoked && ! $isCreatorDeactivated ? (string) $creator->subject : "{$creator->name} ({$creator->subject})";
        $otherAdmins = $this->instanceAdminPresenceService->activeInstanceAdmins()
            ->reject(static fn (User $admin): bool => $admin->is($creator) || ! $admin->isSuperAdmin());

        foreach ($apiKeys as $apiKey) {
            foreach ($otherAdmins as $admin) {
                $admin->notify(new ApiKeyCreatorDemotedNotification($apiKey, $creatorLabel, $isRevoked, $isCreatorDeactivated));
            }
        }
    }

    /**
     * Installation keys that were unexpired and unrevoked when access was lost.
     *
     * @return Collection<int, ApiKey>
     */
    private function affectedInstallationKeys(User $creator, InstanceAdminDemotedEvent $event): Collection
    {
        return ApiKey::query()
            ->where('created_by', $creator->getKey())
            ->whereHas('ownerPrincipal', static fn (Builder $principals) => $principals->where('type', PrincipalTypeEnum::InstanceService))
            ->where('expires_at', '>', $event->demotedAt)
            ->when($event->reason === InstanceAdminDemotionReasonEnum::Deactivated,
                fn (Builder $keys) => $keys->where('revoked_at', '>=', $event->demotedAt)->where('revocation_reason', ApiKeyRevocationReasonEnum::Admin->value),
                fn (Builder $keys) => $keys->whereNull('revoked_at'),
            )
            ->orderBy('id')
            ->get();
    }
}
