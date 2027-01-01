<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\InstanceAdminDemotionReasonEnum;
use App\Enums\OrganisationRoleEnum;
use App\Events\ApiKeyCreatorDeletedEvent;
use App\Models\ApiKey;
use App\Models\ErasureRequest;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\User;
use App\Services\ErasureOrchestratorService;
use App\Services\InstanceAdminDemotionService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Delete an IdP account through the resumable erasure (#220, C17, ErasureOrchestratorService).
 *
 * Deactivates first (Passport tokens revoked, browser sessions cleared, membership
 * principals deactivated, back-channel logout), then revokes every Admin API key this
 * user created (`created_by`) and writes the erasure request in the same transaction, then
 * runs every eraser. The user row ends as an anonymised, soft-deleted tombstone. Self-service
 * profile destroy and any future admin delete share this path, the only one that erases a user.
 */
final class DeleteUserAction
{
    private const int API_KEY_BATCH_SIZE = 100;

    public function __construct(
        private readonly DeactivateUserAction $deactivateUserAction,
        private readonly InstanceAdminDemotionService $instanceAdminDemotionService,
        private readonly ErasureOrchestratorService $erasureOrchestrator,
    ) {}

    /**
     * Side effects: deactivation, API-key revocation, the erasure (a step that fails after the
     * commit leaves the case `failed` for `signaculum:resume-erasures`; the person is locked out
     * already); one InstanceAdminDemotedEvent
     * (`deleted`, never also `deactivated`) when the user was an instance admin; and
     * ApiKeyCreatorDeletedEvent whenever a key that still worked was revoked, admin or not, so
     * the other admins always hear which working keys the deletion revoked. Keys that had
     * already expired are revoked too, but announced to nobody: no integration loses access.
     *
     * @return bool true when the erasure completed; false when it is still pending (a failed step,
     *              or another executor holds the case): the person is locked out either way and
     *              `user.deleted` goes out only when the case closes
     *
     * @throws ValidationException when the target is the last active super-admin
     */
    public function execute(User $user, bool $isSelfDeletion = false): bool
    {
        return $this->instanceAdminDemotionService->track(
            [$user->getKey()],
            InstanceAdminDemotionReasonEnum::Deleted,
            fn (): bool => $this->delete($user, $isSelfDeletion),
        );
    }

    /** Lock organisations before user rows, in the same order as membership writes. */
    private function ensureOrganisationsRetainAnOwner(User $user): void
    {
        $organisations = Organisation::query()
            ->whereHas('memberships', fn ($memberships) => $memberships
                ->where('user_id', $user->id)->whereJsonContains('roles', OrganisationRoleEnum::Owner->value))
            ->select('id')
            ->lockForUpdate()
            ->lazyById();

        foreach ($organisations as $organisation) {
            $others = OrganisationMembership::query()->where('organisation_id', $organisation->id)
                ->where('user_id', '!=', $user->id);
            $hasActiveOtherOwner = (clone $others)
                ->whereJsonContains('roles', OrganisationRoleEnum::Owner->value)
                ->whereHas('user', fn ($owners) => $owners->where('is_active', true))
                ->lockForUpdate()
                ->first(['id']) !== null;

            if (! $hasActiveOtherOwner && $others->lockForUpdate()->first(['id']) !== null) {
                throw ValidationException::withMessages([
                    'password' => __('Transfer ownership or delete your organisation before deleting your account.'),
                ]);
            }
        }
    }

    private function delete(User $user, bool $isSelfDeletion): bool
    {
        // One transaction under the user lock: the deactivation, the key revocation and the case
        // commit together, so no crash leaves a locked-out person without a case to resume.
        // The deactivation's after-commit work (back-channel logout jobs) follows that commit.
        $erasureRequest = DB::transaction(function () use ($user, $isSelfDeletion): ErasureRequest {
            if ($isSelfDeletion) {
                $this->ensureOrganisationsRetainAnOwner($user);
            }

            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            if ($isSelfDeletion) {
                // Logout can rotate the remember token and log the browser metadata.
                // Do it before the erasers run so those writes are covered too.
                Auth::logout();
            }

            ApiKey::query()
                ->where('created_by', $user->getKey())
                ->whereNull('revoked_at')
                ->chunkById(self::API_KEY_BATCH_SIZE, fn (Collection $apiKeys) => $this->revokeKeys($user, $apiKeys));

            // After the revocation above, so the deactivation finds no key left to announce as its own.
            $this->deactivateUserAction->execute($user);

            return $this->erasureOrchestrator->begin($user);
        });

        return $this->erasureOrchestrator->run($erasureRequest) && $erasureRequest->status === ErasureRequest::STATUS_COMPLETED;
    }

    /** @param Collection<int, ApiKey> $apiKeys */
    private function revokeKeys(User $user, Collection $apiKeys): void
    {
        $workingKeyIds = [];

        foreach ($apiKeys as $apiKey) {
            if (! $apiKey->isExpired()) {
                $workingKeyIds[] = $apiKey->public_id;
            }

            $apiKey->forceFill([
                'revoked_at' => now(),
                'previous_key_hash' => null,
                'previous_key_valid_until' => null,
            ])->save();

            activity('api-keys')
                ->causedBy($user)
                ->performedOn($apiKey)
                ->event('revoked')
                ->withProperties(['key_name' => $apiKey->name, 'scopes' => $apiKey->scopes, 'reason' => 'user_deleted'])
                ->log('API key revoked on account deletion');
        }

        if ($workingKeyIds !== []) {
            ApiKeyCreatorDeletedEvent::dispatch($user->subject, $workingKeyIds);
        }
    }
}
