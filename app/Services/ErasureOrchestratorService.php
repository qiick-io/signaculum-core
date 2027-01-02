<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\EraseActivityAction;
use App\Enums\ActivityEventEnum;
use App\Enums\PrincipalTypeEnum;
use App\Enums\WebhookEventEnum;
use App\Models\ApiKey;
use App\Models\ErasureRequest;
use App\Models\OrganisationInvitation;
use App\Models\Principal;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Passport;
use LogicException;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\Access\Erasure\AccessEraser;
use Qiick\ApiKeys\Erasure\ApiKeysEraser;
use Qiick\Audit\Models\Activity;
use Qiick\Oidc\Erasure\OidcEraser;
use Qiick\Outbound\Erasure\OutboundEraser;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookEndpoint;
use Qiick\Settings\Erasure\SettingsEraser;
use Throwable;

/**
 * Signaculum's resumable user erasure (#220, conformance C17), the product orchestrator of the
 * qiick fleet erasure standard (`.qiick/standards/erasure.md`), in the shape of Excubia's
 * (excubia-app #551).
 *
 * begin() is step 0, inside the caller's transaction: it writes the `erasure_requests` row with
 * the encrypted snapshot and locks the person out (inactive, unusable password, no remember token
 * or sessions, every user principal erased, so no key of theirs works). run() then replays every
 * step that is not done, from the snapshot, never from the user row:
 *
 * 1. api-keys: ApiKeysEraser, `anonymise` (owned keys revoked and inert, attribution scrubbed);
 * 2. outbound: OutboundEraser, `delete` (pending deliveries about the person cancelled, bodies
 *    cleared, found by `subject_public_id`);
 * 3. product: passkeys, tokens, codes, sessions, invitations, notifications and upstream OIDC data are erased;
 * 4. settings: SettingsEraser clears the user and last-writer references;
 * 5. access: AccessEraser tombstones principals and removes grants, then the user is tombstoned;
 * 6. audit: EraseActivityAction anonymises the person while preserving the audit chain. Rows under
 *    legal hold are finished after their hold ends, from their own encrypted record.
 * The close transaction records the erasure and queues the subject-only deletion event.
 *
 * Deviation from the standard's step 5, as in Excubia: the user row is kept as an anonymised
 * soft-deleted tombstone instead of a forceDelete, because API keys (`owner_id`, RESTRICT) and
 * audit rows reference it and the trail must stay intact; its email and username become unique
 * tombstones built from the subject, so both can be registered again on every engine.
 *
 * A failed step marks the case `failed` with a code and no message; `signaculum:resume-erasures`
 * retries it. A snapshot that no longer decrypts is `snapshot_unreadable` and is never retried.
 *
 * @phpstan-import-type ErasureSubject from ErasureRequest
 */
final class ErasureOrchestratorService
{
    public const string MODE = ApiKeysEraser::ANONYMISE;

    public const array STEPS = ['api-keys', 'outbound', 'product', 'settings', 'access', 'audit'];

    /** How long one executor holds a case; a crashed executor's case is taken over after it. */
    public const int LEASE_MINUTES = 15;

    /** PostgreSQL, then MySQL and MariaDB: a row lock that is not free at once. */
    private const array LOCK_HELD_SQL_STATES = ['55P03'];

    private const array LOCK_HELD_ERROR_CODES = [3572, 1205];

    private const string ERASED_TEXT = '[erased]';

    public function __construct(
        private readonly PrincipalDirectoryContract $principalDirectory,
        private readonly ApiKeysEraser $apiKeysEraser,
        private readonly OutboundEraser $outboundEraser,
        private readonly OidcEraser $oidcEraser,
        private readonly AccessEraser $accessEraser,
        private readonly SettingsEraser $settingsEraser,
        private readonly EraseActivityAction $eraseActivityAction,
        private readonly WebhookDispatcherService $webhookDispatcher,
    ) {}

    /**
     * Step 0. Call it inside a transaction; an open case of the same user is returned instead of
     * a second one. The user row is locked first, so two deletions write one case.
     *
     * Side effects: deactivates the user, erases their user principals, deletes their sessions.
     */
    public function begin(User $user): ErasureRequest
    {
        // Every column, under the row lock, whatever the caller loaded.
        $user = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

        $openRequest = ErasureRequest::query()
            ->where('user_id', $user->getKey())
            ->where('status', '!=', ErasureRequest::STATUS_COMPLETED)
            ->first();

        if ($openRequest instanceof ErasureRequest) {
            return $openRequest;
        }

        $principals = Principal::query()->where('user_id', $user->getKey())->get();
        /** @var array<string, int> $apiKeyIdsByPublicId */
        $apiKeyIdsByPublicId = ApiKey::query()->where('owner_id', $user->getKey())->pluck('id', 'public_id')->all();
        $verifiedEmail = $user->email_verified_at !== null ? $user->email : null;
        $emailOwnedSince = $user->email_verified_at !== null && $user->email_assigned_at !== null
            ? $user->email_assigned_at->max($user->email_verified_at)->toIso8601String()
            : null;

        $erasureRequest = ErasureRequest::query()->create([
            'mode' => self::MODE,
            'status' => ErasureRequest::STATUS_PENDING,
            'steps' => array_fill_keys(self::STEPS, ['status' => 'pending']),
            'subject' => [
                'userId' => (string) $user->getKey(),
                'userPublicId' => $user->subject,
                'publicIds' => [...$principals->modelKeys(), ...array_keys($apiKeyIdsByPublicId)],
                'identifiers' => array_values(array_filter([
                    $verifiedEmail,
                    filter_var($user->last_login_ip, FILTER_VALIDATE_IP) !== false ? $user->last_login_ip : null,
                ], is_string(...))),
                'verifiedEmail' => $verifiedEmail,
                'emailOwnedSince' => $emailOwnedSince,
                'invitationIds' => $this->acceptedInvitationIds($user),
                'apiKeyIdsByPublicId' => $apiKeyIdsByPublicId,
            ],
            'user_id' => $user->getKey(),
            'requested_at' => now(),
        ]);

        // From here on no login path accepts the user, and no key of their principals works.
        $user->forceFill(['is_active' => false, 'password' => Str::random(64), 'remember_token' => null])->saveQuietly();
        // A quiet save raises no model event, so the resolver would keep the account active.
        app(EffectivePermissionResolver::class)->forget($user);
        DB::connection(config('session.connection'))->table(config()->string('session.table'))->where('user_id', $user->getKey())->delete();

        foreach ($principals as $principal) {
            if ($principal->type === PrincipalTypeEnum::User->value) {
                $this->principalDirectory->markErased($principal);
            }
        }

        return $erasureRequest;
    }

    /**
     * From the activity log, which outlives a deleted organisation, and from the invitations, which
     * outlive the entry of the acceptance once that is purged.
     *
     * @return list<string>
     */
    private function acceptedInvitationIds(User $user): array
    {
        $loggedIds = Activity::query()
            ->where('event', ActivityEventEnum::OrganisationInvitationAccepted->value)
            ->where('causer_type', $user->getMorphClass())
            ->where('causer_id', (string) $user->getKey())
            ->get(['id', 'properties'])
            ->map(static fn (Activity $entry): mixed => $entry->properties?->get('invitation_id'))
            ->filter(static fn (mixed $invitationId): bool => is_string($invitationId));
        $storedIds = OrganisationInvitation::query()->where('accepted_by_user_id', $user->getKey())->pluck('public_id');

        return array_values(array_unique([...$loggedIds->all(), ...$storedIds->all()]));
    }

    /**
     * Claims the case and runs every step that is not done, then closes it. Never throws for a
     * failed step: the case is left `failed` with a code for `signaculum:resume-erasures`.
     *
     * Only one executor advances a case: the claim is a compare-and-set on the status and the
     * lease, and every checkpoint and the close check the claim token under a row lock.
     *
     * @return bool false when a step failed or the snapshot is unreadable; true when the case is
     *              closed, was already closed, or another executor holds it
     */
    public function run(ErasureRequest $erasureRequest, bool $isDryRun = false): bool
    {
        try {
            $subject = $erasureRequest->readSubject();
        } catch (DecryptException) {
            if (! $isDryRun) {
                $erasureRequest->forceFill(['status' => ErasureRequest::STATUS_FAILED, 'last_error_code' => ErasureRequest::ERROR_SNAPSHOT_UNREADABLE])->save();
                // The admin channel: the log names the case, never the person.
                Log::error('A user erasure cannot read its snapshot and needs an admin.', ['erasure_request_id' => $erasureRequest->id]);
            }

            return false;
        }

        if ($subject === null || $erasureRequest->status === ErasureRequest::STATUS_COMPLETED || $isDryRun) {
            return true;
        }

        $claimToken = Str::random(40);

        try {
            $isClaimed = $this->claim($erasureRequest, $claimToken);
        } catch (Throwable $exception) {
            Log::warning('A user erasure could not be claimed.', ['erasure_request_id' => $erasureRequest->id, 'exception' => $exception::class]);

            return false;
        }

        if (! $isClaimed) {
            return true;
        }

        foreach (self::STEPS as $step) {
            if (($erasureRequest->steps[$step]['status'] ?? null) === 'done') {
                continue;
            }

            try {
                $isHeld = $this->runFencedStep($erasureRequest, $step, $subject, $claimToken);
            } catch (Throwable $exception) {
                // No message and no exception: a query's bindings would carry the person's data.
                Log::warning('A user erasure step failed.', ['erasure_request_id' => $erasureRequest->id, 'step' => $step, 'exception' => $exception::class]);
                $this->checkpoint($erasureRequest, $claimToken, ['status' => ErasureRequest::STATUS_FAILED, 'last_error_code' => 'step_failed:'.$step, 'claim_token' => null, 'claimed_until' => null]);

                return false;
            }

            if (! $isHeld) {
                return true;
            }
        }

        try {
            $this->close($erasureRequest, $claimToken);
        } catch (Throwable $exception) {
            Log::warning('A user erasure could not be closed.', ['erasure_request_id' => $erasureRequest->id, 'exception' => $exception::class]);
            $this->checkpoint($erasureRequest, $claimToken, ['status' => ErasureRequest::STATUS_FAILED, 'last_error_code' => 'close_failed', 'claim_token' => null, 'claimed_until' => null]);

            return false;
        }

        return true;
    }

    /**
     * Locks the user's row and refuses the write once their erasure began. Call it first in the
     * transaction of a write that would bring the person back or store their data again
     * (reactivation, a profile edit, a new membership): a step already done is never replayed,
     * so data written after it would outlive the erasure. Every change of an email takes it, so the
     * address stays taken until the access step frees it.
     *
     * @throws ValidationException when the user is being erased
     */
    public function lockLiveUser(User $user): void
    {
        $lockedUser = User::withTrashed()->whereKey($user->getKey())->lockForUpdate()->first();

        if ($lockedUser?->trashed() || $this->hasOpenCaseNow($user)) {
            throw ValidationException::withMessages([
                'user' => __('This account is being deleted.'),
            ]);
        }
    }

    /**
     * A locking read, because on MySQL a transaction that already read something would not see a case
     * committed since. It never waits: the executor of a step holds its case and may want the user row.
     */
    private function hasOpenCaseNow(User $user): bool
    {
        try {
            return ErasureRequest::query()->where('user_id', $user->getKey())->where('status', '!=', ErasureRequest::STATUS_COMPLETED)
                ->lock('for update nowait')->first(['id']) !== null;
        } catch (QueryException $exception) {
            // Another session holds the case: a step is running.
            if (in_array($exception->errorInfo[0] ?? null, self::LOCK_HELD_SQL_STATES, true) || in_array($exception->errorInfo[1] ?? null, self::LOCK_HELD_ERROR_CODES, true)) {
                return true;
            }

            throw $exception;
        }
    }

    /**
     * Runs one step inside the transaction that locks the case and checks the claim token, and
     * marks it `committed` in it, then `done` once the commit and the erasers' after-commit work
     * (cache entries forgotten, their events dispatched) returned. A crash in between leaves it
     * `committed`, and the next run repeats the step, which is idempotent. The package erasers
     * join this transaction as a savepoint.
     *
     * @param  ErasureSubject  $subject
     * @return bool false when another executor holds the case
     */
    private function runFencedStep(ErasureRequest $erasureRequest, string $step, array $subject, string $claimToken): bool
    {
        $isHeld = DB::transaction(function () use ($erasureRequest, $step, $subject, $claimToken): bool {
            $stored = $this->lockHeldCase($erasureRequest, $claimToken);

            if ($stored === null) {
                return false;
            }

            // A step left `committed` by a crash already changed rows: its replay adds to that count.
            $earlierChanged = ($stored->steps[$step]['status'] ?? null) === 'committed' ? (int) ($stored->steps[$step]['changed'] ?? 0) : 0;
            // Art. 19: the webhook endpoints the person's data went to, read before the outbound
            // eraser removes the deliveries that name them (kept across a replay).
            $recipients = $step === 'outbound'
                ? array_values(array_unique([...($stored->steps[$step]['recipients'] ?? []), ...$this->webhookRecipientsOf($subject['userPublicId'])]))
                : null;
            $changed = $earlierChanged + $this->runStep($stored, $step, $subject);
            // The access step frees the email, which lockLiveUser() keeps in place until then. So
            // later activity that only names the email is someone else's. A replay keeps the first value.
            $lastActivityId = $step === 'access'
                ? $stored->steps[$step]['last_activity_id'] ?? (int) Activity::query()->useWritePdo()->max('id')
                : null;
            $stored->forceFill([
                'steps' => [...$stored->steps, $step => ['status' => 'committed', 'changed' => $changed, ...($recipients === null ? [] : ['recipients' => $recipients]), ...($lastActivityId === null ? [] : ['last_activity_id' => $lastActivityId])]],
                'claimed_until' => now()->addMinutes(self::LEASE_MINUTES),
            ])->save();
            $erasureRequest->setRawAttributes($stored->getAttributes(), true);

            return true;
        });

        return $isHeld && $this->checkpoint($erasureRequest, $claimToken, [
            'steps' => [...$erasureRequest->steps, $step => [...$erasureRequest->steps[$step], 'status' => 'done']],
        ]);
    }

    /**
     * Public ids of the webhook endpoints that hold or were sent a delivery about the person: the
     * recipients the operator tells of the erasure (GDPR Art. 19). Endpoint ids only, no personal
     * data; deliveries already pruned (90 days) are no longer known.
     *
     * @return list<string>
     */
    private function webhookRecipientsOf(string $userPublicId): array
    {
        return array_values(WebhookEndpoint::query()
            ->whereIn('id', WebhookDelivery::query()->where('subject_public_id', strtolower($userPublicId))->select('endpoint_id'))
            ->orderBy('public_id')
            ->pluck('public_id')
            ->map(static fn (mixed $publicId): string => (string) $publicId)
            ->all());
    }

    /**
     * Takes the case when it is pending, failed, or running under a lease that ran out.
     */
    private function claim(ErasureRequest $erasureRequest, string $claimToken): bool
    {
        $isClaimed = ErasureRequest::query()
            ->whereKey($erasureRequest->id)
            ->where(fn ($query) => $query
                ->whereIn('status', [ErasureRequest::STATUS_PENDING, ErasureRequest::STATUS_FAILED])
                ->orWhere(fn ($runningQuery) => $runningQuery->where('status', ErasureRequest::STATUS_RUNNING)->where('claimed_until', '<', now())))
            ->where(fn ($query) => $query->whereNull('last_error_code')->orWhere('last_error_code', '!=', ErasureRequest::ERROR_SNAPSHOT_UNREADABLE))
            ->update([
                'status' => ErasureRequest::STATUS_RUNNING,
                'claim_token' => $claimToken,
                'claimed_until' => now()->addMinutes(self::LEASE_MINUTES),
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => now(),
            ]) === 1;

        if ($isClaimed) {
            // The steps as stored now, not as this executor first read them.
            $erasureRequest->refresh();
        }

        return $isClaimed;
    }

    /**
     * Writes `$changes` only while this executor still holds the case, and renews its lease.
     *
     * @param  array<string, mixed>  $changes
     */
    private function checkpoint(ErasureRequest $erasureRequest, string $claimToken, array $changes): bool
    {
        return DB::transaction(function () use ($erasureRequest, $claimToken, $changes): bool {
            $stored = $this->lockHeldCase($erasureRequest, $claimToken);

            if ($stored === null) {
                return false;
            }

            $stored->forceFill(['claimed_until' => now()->addMinutes(self::LEASE_MINUTES), ...$changes])->save();
            $erasureRequest->setRawAttributes($stored->getAttributes(), true);

            return true;
        });
    }

    /**
     * The case row, locked, while this executor still holds it; null when another one took it.
     */
    private function lockHeldCase(ErasureRequest $erasureRequest, string $claimToken): ?ErasureRequest
    {
        $stored = ErasureRequest::query()->whereKey($erasureRequest->id)->lockForUpdate()->first();

        return $stored instanceof ErasureRequest && $stored->claim_token === $claimToken && $stored->status === ErasureRequest::STATUS_RUNNING
            ? $stored
            : null;
    }

    /**
     * @param  ErasureSubject  $subject
     * @return int rows changed
     */
    private function runStep(ErasureRequest $erasureRequest, string $step, array $subject): int
    {
        ['userId' => $userId, 'userPublicId' => $userPublicId, 'publicIds' => $publicIds] = $subject;
        // Earlier snapshots mixed verified and user-entered values without recording their source.
        $identifiers = array_key_exists('verifiedEmail', $subject) ? $subject['identifiers'] : [];

        return match ($step) {
            'api-keys' => $this->apiKeysEraser->erase($userId, $userPublicId, ApiKeysEraser::ANONYMISE, $publicIds, $identifiers)->changed(),
            'outbound' => $this->outboundEraser->erase($userId, $userPublicId, OutboundEraser::DELETE, $publicIds)->changed(),
            'product' => $this->oidcEraser->erase($userId, $userPublicId, OidcEraser::ANONYMISE)->changed()
                + $this->eraseProductData($userId, $subject['verifiedEmail'] ?? null),
            'settings' => $this->settingsEraser->erase($userId, $userPublicId, SettingsEraser::ANONYMISE, $publicIds, $identifiers)->changed(),
            'access' => $this->accessEraser->erase($userId, $userPublicId, AccessEraser::ANONYMISE, $publicIds, $identifiers)->changed()
                + $this->tombstoneUser($userId, $userPublicId),
            'audit' => $this->eraseActivityAction->execute($erasureRequest->id, [
                'userId' => $userId,
                'userPublicId' => $userPublicId,
                'publicIds' => $publicIds,
                'identifiers' => $identifiers,
                'verifiedEmail' => $subject['verifiedEmail'] ?? null,
                'emailOwnedSince' => $subject['emailOwnedSince'] ?? null,
                'invitationIds' => $subject['invitationIds'] ?? [],
            ], $erasureRequest->steps['access']['last_activity_id'] ?? throw new LogicException('The access step runs before the audit step.')),
            default => throw new LogicException('Unknown erasure step.'),
        };
    }

    /** Delete the product's dedicated rows before tombstoning the account. */
    private function eraseProductData(string $userId, ?string $verifiedEmail): int
    {
        $morphClass = (new User)->getMorphClass();
        $accessTokens = Passport::token()->newQuery()->where('user_id', $userId);

        $changed = DB::table('passkeys')->where('user_id', $userId)->delete()
            + Passport::refreshToken()->newQuery()->whereIn('access_token_id', (clone $accessTokens)->select('id'))->delete()
            + $accessTokens->delete()
            + Passport::authCode()->newQuery()->where('user_id', $userId)->delete()
            + DB::table('oauth_device_codes')->where('user_id', $userId)->delete()
            + DB::table('client_sessions')->where('user_id', $userId)->delete()
            + DB::table('oidc_sessions')->where('user_id', $userId)->delete();

        $invitations = DB::table('organisation_invitations')->where('accepted_by_user_id', $userId);

        if ($verifiedEmail !== null) {
            $changed += DB::table('email_login_codes')->where('email', $verifiedEmail)->delete()
                + DB::table('password_reset_tokens')->where('email', $verifiedEmail)->delete();
            // An invitation accepted by a previous owner of the address belongs to that account.
            $invitations->orWhere(fn (Builder $pending) => $pending->where('email', $verifiedEmail)->whereNull('accepted_at'));
        }

        $changed += $invitations->delete()
            // Rows that exist only for the person: the erased tombstone must not stay a member, an
            // owner the last-owner rule would count, of any organisation.
            + DB::table('organisation_user')->where('user_id', $userId)->delete()
            + DB::table('notifications')->where('notifiable_type', $morphClass)->where('notifiable_id', $userId)->delete();

        // Agents the person owned (#317) are suspended by markErased(), and the access step renames
        // the principals; the name an admin typed ("Ann's report bot") also sits on their client.
        // shortcut: directly owned agents only, the only kind Admin → Agents creates.
        $changed += DB::table('oauth_clients')
            ->whereIn('principal_id', Principal::query()
                ->select('id')
                ->whereIn('type', PrincipalTypeEnum::agentValues())
                ->whereIn('owner_principal_id', Principal::query()->select('id')->where('user_id', $userId)))
            ->where('name', '!=', self::ERASED_TEXT)
            ->update(['name' => self::ERASED_TEXT]);

        return $changed;
    }

    /**
     * The user row becomes a soft-deleted tombstone: personal columns replaced, the email and
     * username by unique values from the subject, so both can be registered again.
     */
    private function tombstoneUser(string $userId, string $userPublicId): int
    {
        $user = User::withTrashed()->whereKey($userId)->lockForUpdate()->first();

        if (! $user instanceof User || $user->trashed()) {
            return 0;
        }

        // Unique tombstones from the subject; should another account already hold one (the
        // values are valid input), a random suffix keeps the step from failing on every retry.
        $email = 'deleted+'.$userPublicId.'@example.invalid';
        $username = 'deleted_'.str_replace('-', '', $userPublicId);

        if (User::withTrashed()->whereKeyNot($user->getKey())->where('email', $email)->exists()) {
            $email = 'deleted+'.$userPublicId.'.'.Str::lower(Str::random(8)).'@example.invalid';
        }

        if (User::withTrashed()->whereKeyNot($user->getKey())->where('username', $username)->exists()) {
            $username .= '_'.Str::lower(Str::random(8));
        }

        // Quiet: erasing the row must not log a new activity entry with the old values.
        $user->forceFill([
            'first_name' => 'Deleted',
            'last_name' => null,
            'email' => $email,
            'username' => $username,
            'locale' => null,
            'timezone' => 'UTC',
            'ldap_guid' => null,
            'ldap_dn' => null,
            'is_active' => false,
            'email_verified_at' => null,
            'email_assigned_at' => null,
            'failed_login_attempts' => 0,
            'locked_until' => null,
            'password' => Str::random(64),
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'last_login_at' => null,
            'last_login_ip' => null,
            'remember_token' => null,
        ])->saveQuietly();
        $user->deleteQuietly();

        // The user lock also fences LDAP staging: no scan can reinsert this ID after unlinking.
        return 1 + DB::table('ldap_sync_seen_users')->where('user_id', $userId)->delete();
    }

    /**
     * One audit entry with the case id and the counts, then the case closes and forgets the
     * person, in one transaction, only by the executor that holds it. The entry is a plain row:
     * no causer, no request IP or user agent.
     */
    private function close(ErasureRequest $erasureRequest, string $claimToken): void
    {
        DB::transaction(function () use ($erasureRequest, $claimToken): void {
            $stored = $this->lockHeldCase($erasureRequest, $claimToken);

            if ($stored === null) {
                return;
            }

            $userPublicId = $stored->readSubject()['userPublicId'] ?? null;

            // Relying parties hear of the deletion only once it is complete, from the same
            // transaction (an outbox), so a resumed case announces it too and a failed one never.
            if (is_string($userPublicId)) {
                $this->webhookDispatcher->dispatch(WebhookEventEnum::UserDeleted, ['id' => $userPublicId]);
            }

            $auditEntry = new Activity;
            $auditEntry->forceFill([
                'log_name' => 'default',
                'event' => ActivityEventEnum::ErasureCompleted->value,
                'description' => 'User erased',
                'properties' => [
                    'erasure_request_id' => $stored->id,
                    'changed' => array_map(static fn (array $step): int => $step['changed'] ?? 0, $stored->steps),
                    // GDPR Art. 19: the endpoints to tell; they also receive `user.deleted` when subscribed.
                    'webhook_recipient_endpoint_ids' => $stored->steps['outbound']['recipients'] ?? [],
                ],
            ]);
            $auditEntry->setAttribute('schema_version', Activity::currentSchemaVersion());
            $auditEntry->save();

            $stored->forceFill([
                'status' => ErasureRequest::STATUS_COMPLETED,
                'completed_at' => now(),
                'subject' => null,
                'user_id' => null,
                'claim_token' => null,
                'claimed_until' => null,
                'last_error_code' => null,
            ])->save();
            $erasureRequest->setRawAttributes($stored->getAttributes(), true);
        });
    }
}
