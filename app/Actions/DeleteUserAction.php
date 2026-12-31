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
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');

        foreach ($organisations as $organisationId) {
            $memberships = OrganisationMembership::query()->where('organisation_id', $organisationId)
                ->lockForUpdate()->get(['user_id', 'roles']);
            $others = $memberships->where('user_id', '!=', $user->id);
            $otherOwnerIds = $others->filter(fn (OrganisationMembership $membership): bool => $membership->hasRole(OrganisationRoleEnum::Owner))->pluck('user_id');

            if ($others->isNotEmpty() && ! User::query()->useWritePdo()->whereKey($otherOwnerIds->all())->where('is_active', true)->exists()) {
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
        [$revokedApiKeyPublicIds, $erasureRequest] = DB::transaction(function () use ($user, $isSelfDeletion): array {
            if ($isSelfDeletion) {
                $this->ensureOrganisationsRetainAnOwner($user);
            }

            User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            if ($isSelfDeletion) {
                // Logout can rotate the remember token and log the browser metadata.
                // Do it before the erasers run so those writes are covered too.
                Auth::logout();
            }

            $apiKeys = ApiKey::query()
                ->where('created_by', $user->getKey())
                ->whereNull('revoked_at')
                ->get();

            foreach ($apiKeys as $apiKey) {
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

            // After the revocation above, so the deactivation finds no key left to announce as its own.
            $this->deactivateUserAction->execute($user);

            return [
                array_values($apiKeys
                    ->reject(static fn (ApiKey $apiKey): bool => $apiKey->isExpired())
                    ->map(static fn (ApiKey $apiKey): string => $apiKey->public_id)
                    ->all()),
                $this->erasureOrchestrator->begin($user),
            ];
        });

        // Before the erasers run: the listener names the creator to the other admins.
        if ($revokedApiKeyPublicIds !== []) {
            ApiKeyCreatorDeletedEvent::dispatch($user->subject, $revokedApiKeyPublicIds);
        }

        return $this->erasureOrchestrator->run($erasureRequest) && $erasureRequest->status === ErasureRequest::STATUS_COMPLETED;
    }
}
