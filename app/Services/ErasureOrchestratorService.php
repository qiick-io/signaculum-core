<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ActivityEventEnum;
use App\Enums\PrincipalTypeEnum;
use App\Enums\WebhookEventEnum;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\ErasureRequest;
use App\Models\Principal;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Passport;
use LogicException;
use Qiick\Access\Erasure\AccessEraser;
use Qiick\Access\Principals\PrincipalDirectory;
use Qiick\ApiKeys\Erasure\ApiKeysEraser;
use Qiick\Outbound\Erasure\OutboundEraser;
use Qiick\Outbound\Models\WebhookDelivery;
use Qiick\Outbound\Models\WebhookEndpoint;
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
 * 3. product: passkeys, OAuth tokens, codes and OIDC sessions, email login codes, reset tokens,
 *    invitations to their email and notifications deleted; the person's values replaced by
 *    `[erased]` in the activity log (their own model events, the request data of rows they
 *    caused, failed logins under their email or username);
 * 4. access: AccessEraser, `anonymise` (principals tombstoned, group memberships and role grants
 *    deleted), then the user row becomes an anonymised, soft-deleted tombstone;
 * 5. close: the `user.deleted` webhook (subject only), one `erasure_completed` activity entry
 *    (case id and counts), then `completed` with the snapshot and the user link dropped, in one
 *    transaction.
 *
 * Deviation from the standard's step 5, as in Excubia: the user row is kept as an anonymised
 * soft-deleted tombstone instead of a forceDelete, because API keys (`owner_id`, RESTRICT) and
 * audit rows reference it and the trail must stay intact; its email and username become unique
 * tombstones built from the subject, so both can be registered again on every engine.
 * Organisation memberships stay as links to the tombstone. No oidc, http-basics, settings or
 * audit package is installed, so those steps of the standard do not exist here.
 *
 * A failed step marks the case `failed` with a code and no message; `signaculum:resume-erasures`
 * retries it. A snapshot that no longer decrypts is `snapshot_unreadable` and is never retried.
 *
 * @phpstan-import-type ErasureSubject from ErasureRequest
 */
final class ErasureOrchestratorService
{
    public const string MODE = ApiKeysEraser::ANONYMISE;

    public const array STEPS = ['api-keys', 'outbound', 'product', 'access'];

    /** How long one executor holds a case; a crashed executor's case is taken over after it. */
    public const int LEASE_MINUTES = 15;

    private const string ERASED_TEXT = '[erased]';

    /** Attribute names whose values are personal wherever the user's own model events hold them. */
    private const array PERSONAL_ATTRIBUTES = ['first_name', 'last_name', 'name', 'email', 'username', 'last_login_ip', 'ldap_dn', 'ldap_guid'];

    /** The request data every activity records (AppServiceProvider): the person's own when they caused it. */
    private const array REQUEST_ATTRIBUTES = ['ip', 'user_agent', 'identifier'];

    public function __construct(
        private readonly PrincipalDirectory $principalDirectory,
        private readonly ApiKeysEraser $apiKeysEraser,
        private readonly OutboundEraser $outboundEraser,
        private readonly AccessEraser $accessEraser,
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

        $erasureRequest = ErasureRequest::query()->create([
            'mode' => self::MODE,
            'status' => ErasureRequest::STATUS_PENDING,
            'steps' => array_fill_keys(self::STEPS, ['status' => 'pending']),
            'subject' => [
                'userId' => (string) $user->getKey(),
                'userPublicId' => $user->subject,
                'publicIds' => [...$principals->modelKeys(), ...array_keys($apiKeyIdsByPublicId)],
                // Only values specific enough to search free text everywhere: a lone first name
                // would match other people's text ("Ann" in "Annual"). The user's own activity
                // rows lose their name columns by key (PERSONAL_ATTRIBUTES) instead.
                'identifiers' => array_values(array_unique(array_filter(
                    [$user->email, $user->username, $user->name, $user->last_login_ip],
                    static fn (mixed $identifier): bool => is_string($identifier) && mb_strlen(trim($identifier)) >= 3,
                ))),
                'email' => $user->email,
                'apiKeyIdsByPublicId' => $apiKeyIdsByPublicId,
            ],
            'user_id' => $user->getKey(),
            'requested_at' => now(),
        ]);

        // From here on no login path accepts the user, and no key of their principals works.
        $user->forceFill(['is_active' => false, 'password' => Str::random(64), 'remember_token' => null])->saveQuietly();
        DB::connection(config('session.connection'))->table(config()->string('session.table'))->where('user_id', $user->getKey())->delete();

        foreach ($principals as $principal) {
            if ($principal->type === PrincipalTypeEnum::User->value) {
                $this->principalDirectory->markErased($principal);
            }
        }

        return $erasureRequest;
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
     * Whether the user's erasure began: an open case, or the tombstone it left. Reactivation and
     * writes to the person's data refuse such a user (call it under the user's row lock, which
     * begin() holds too, so a write either commits before the case or is refused).
     */
    public function isBeingErased(User $user): bool
    {
        return User::withTrashed()->whereKey($user->getKey())->whereNotNull('deleted_at')->exists()
            || ErasureRequest::query()->where('user_id', $user->getKey())->where('status', '!=', ErasureRequest::STATUS_COMPLETED)->exists();
    }

    /**
     * Locks the user's row and refuses the write once their erasure began. Call it first in the
     * transaction of a write that would bring the person back or store their data again
     * (reactivation, a profile edit, a new membership): a step already done is never replayed,
     * so data written after it would outlive the erasure.
     *
     * @throws ValidationException when the user is being erased
     */
    public function lockLiveUser(User $user): void
    {
        User::withTrashed()->whereKey($user->getKey())->lockForUpdate()->first();

        if ($this->isBeingErased($user)) {
            throw ValidationException::withMessages([
                'user' => __('This account is being deleted.'),
            ]);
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
            $changed = $earlierChanged + $this->runStep($step, $subject);
            $stored->forceFill([
                'steps' => [...$stored->steps, $step => ['status' => 'committed', 'changed' => $changed, ...($recipients === null ? [] : ['recipients' => $recipients])]],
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
    private function runStep(string $step, array $subject): int
    {
        ['userId' => $userId, 'userPublicId' => $userPublicId, 'publicIds' => $publicIds, 'identifiers' => $identifiers] = $subject;

        return match ($step) {
            'api-keys' => $this->apiKeysEraser->erase($userId, $userPublicId, ApiKeysEraser::ANONYMISE, $publicIds, $identifiers)->changed(),
            'outbound' => $this->outboundEraser->erase($userId, $userPublicId, OutboundEraser::DELETE, $publicIds)->changed(),
            'product' => $this->eraseProductData($userId, $subject['email'], $identifiers),
            'access' => $this->accessEraser->erase($userId, $userPublicId, AccessEraser::ANONYMISE, $publicIds, $identifiers)->changed()
                + $this->tombstoneUser($userId, $userPublicId),
            default => throw new LogicException('Unknown erasure step.'),
        };
    }

    /**
     * What exists only for the person goes; activity rows stay, with the person's values replaced
     * in their payloads: their own model events, the request data of rows they caused, and failed
     * logins under their email or username.
     *
     * @param  list<string>  $identifiers
     */
    private function eraseProductData(string $userId, string $email, array $identifiers): int
    {
        $morphClass = (new User)->getMorphClass();
        $accessTokenIds = Passport::token()->newQuery()->where('user_id', $userId)->pluck('id');

        $changed = DB::table('passkeys')->where('user_id', $userId)->delete()
            + Passport::refreshToken()->newQuery()->whereIn('access_token_id', $accessTokenIds)->delete()
            + Passport::token()->newQuery()->whereKey($accessTokenIds)->delete()
            + Passport::authCode()->newQuery()->where('user_id', $userId)->delete()
            + DB::table('oauth_device_codes')->where('user_id', $userId)->delete()
            + DB::table('client_sessions')->where('user_id', $userId)->delete()
            + DB::table('oidc_sessions')->where('user_id', $userId)->delete()
            // The subject's own email field, never the free-text identifiers: a name may equal
            // another account's email.
            + DB::table('email_login_codes')->where('email', $email)->delete()
            + DB::table('password_reset_tokens')->where('email', $email)->delete()
            + DB::table('organization_invitations')->where('email', $email)->delete()
            // Rows that exist only for the person: the erased tombstone must not stay a member, an
            // owner the last-owner rule would count, of any organisation.
            + DB::table('organization_user')->where('user_id', $userId)->delete()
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

        $activities = Activity::query()->where(fn ($query) => $query
            ->where(fn ($subjectQuery) => $subjectQuery->where('subject_type', $morphClass)->where('subject_id', $userId))
            ->orWhere(fn ($causerQuery) => $causerQuery->where('causer_type', $morphClass)->where('causer_id', $userId)));

        foreach ($activities->cursor() as $activity) {
            // Only the user's own model events hold their attributes; a row they caused about an
            // application keeps the application's `name`.
            $isAboutUser = $activity->subject_type === $morphClass && (string) $activity->subject_id === $userId;
            $isCausedByUser = $activity->causer_type === $morphClass && (string) $activity->causer_id === $userId;
            $changed += $this->scrubActivity($activity, $identifiers, $isAboutUser, $isCausedByUser);
        }

        // Failed logins are anonymous rows: the typed email or username is their only link.
        $loginIdentifiers = array_map(mb_strtolower(...), [$email, ...$identifiers]);

        foreach (Activity::query()->where('event', 'failed')->whereNull('causer_id')->cursor() as $failedLogin) {
            $typedIdentifier = $failedLogin->properties?->get('identifier');

            if (is_string($typedIdentifier) && in_array(mb_strtolower($typedIdentifier), $loginIdentifiers, true)) {
                $changed += $this->scrubActivity($failedLogin, [$email, ...$identifiers], false, true);
            }
        }

        return $changed + $this->scrubActivityNamingPerson([$email, ...$identifiers]);
    }

    /**
     * Rows someone else caused can still name the person (an invitation logs the invitee's email
     * on the organisation, attributed to the inviter): every row whose payload holds an
     * identifier, found by its text as stored (plain or JSON-escaped), has it replaced. Request
     * data of those rows stays: it belongs to whoever acted.
     *
     * @param  list<string>  $identifiers
     */
    private function scrubActivityNamingPerson(array $identifiers): int
    {
        $identifiers = array_values(array_unique($identifiers));
        $changed = 0;
        $searchTexts = [];

        foreach ($identifiers as $identifier) {
            $searchTexts[] = $identifier;
            $searchTexts[] = substr(json_encode($identifier, JSON_THROW_ON_ERROR), 1, -1);
        }

        // JSON columns compare as text: PostgreSQL has no LIKE on json, MySQL wants a cast.
        $textType = DB::connection()->getDriverName() === 'mysql' || DB::connection()->getDriverName() === 'mariadb' ? 'CHAR' : 'TEXT';
        $rows = Activity::query()->where(function ($query) use ($searchTexts, $textType): void {
            foreach (array_unique($searchTexts) as $searchText) {
                // `!` escapes the wildcards on every engine (SQLite has no default escape).
                $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $searchText).'%';

                foreach (['properties', 'attribute_changes'] as $column) {
                    $query->orWhereRaw("LOWER(CAST({$column} AS {$textType})) LIKE ? ESCAPE '!'", [mb_strtolower($pattern)]);
                }
            }
        });

        foreach ($rows->cursor() as $activity) {
            $changed += $this->scrubActivity($activity, $identifiers, false, false);
        }

        return $changed;
    }

    /**
     * Writes the scrubbed payloads with the query builder (no model event, no new activity).
     *
     * @param  list<string>  $identifiers
     * @return int 1 when the row changed
     */
    private function scrubActivity(Activity $activity, array $identifiers, bool $isAboutUser, bool $isCausedByUser): int
    {
        $properties = $activity->properties?->toArray() ?? [];
        $attributeChanges = $activity->attribute_changes?->toArray() ?? [];
        $scrubbedProperties = $this->scrub($properties, $identifiers, $isAboutUser, $isCausedByUser);
        $scrubbedAttributeChanges = $this->scrub($attributeChanges, $identifiers, $isAboutUser, false);

        if ($scrubbedProperties === $properties && $scrubbedAttributeChanges === $attributeChanges) {
            return 0;
        }

        DB::table($activity->getTable())->where('id', $activity->id)->update([
            'properties' => json_encode($scrubbedProperties, JSON_THROW_ON_ERROR),
            'attribute_changes' => $activity->attribute_changes === null ? null : json_encode($scrubbedAttributeChanges, JSON_THROW_ON_ERROR),
        ]);

        return 1;
    }

    /**
     * Every identifier in a string becomes `[erased]`, at any depth, and so does every value of a
     * personal attribute of the user's own model events (an old name the snapshot no longer
     * knows) and the request data of a row they caused.
     *
     * @param  array<array-key, mixed>  $payload
     * @param  list<string>  $identifiers
     * @return array<array-key, mixed>
     */
    private function scrub(array $payload, array $identifiers, bool $isAboutUser, bool $isCausedByUser): array
    {
        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $payload[$key] = $this->scrub($value, $identifiers, $isAboutUser, false);
            } elseif ($isCausedByUser && in_array($key, self::REQUEST_ATTRIBUTES, true) && $value !== null && $value !== self::ERASED_TEXT) {
                $payload[$key] = self::ERASED_TEXT;
            } elseif ($isAboutUser && in_array($key, self::PERSONAL_ATTRIBUTES, true) && $value !== null && $value !== self::ERASED_TEXT) {
                $payload[$key] = self::ERASED_TEXT;
            } elseif (is_string($value) && $identifiers !== [] && Str::contains($value, $identifiers, ignoreCase: true)) {
                $payload[$key] = str_ireplace($identifiers, self::ERASED_TEXT, $value);
            }
        }

        return $payload;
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

        return 1;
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

            DB::table((new Activity)->getTable())->insert([
                'log_name' => 'default',
                'event' => ActivityEventEnum::ErasureCompleted->value,
                'description' => 'User erased',
                'properties' => json_encode([
                    'erasure_request_id' => $stored->id,
                    'changed' => array_map(static fn (array $step): int => $step['changed'] ?? 0, $stored->steps),
                    // GDPR Art. 19: the endpoints to tell; they also receive `user.deleted` when subscribed.
                    'webhook_recipient_endpoint_ids' => $stored->steps['outbound']['recipients'] ?? [],
                ], JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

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
