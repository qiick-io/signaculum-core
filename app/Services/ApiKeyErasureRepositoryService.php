<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ApiKey;
use App\Models\ErasureRequest;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\ApiKeys\Contracts\ApiKeyErasureRepositoryContract;
use Qiick\ApiKeys\Enums\ApiKeyRevocationReasonEnum;
use Qiick\ApiKeys\Erasure\ApiKeysEraser;
use SensitiveParameter;

/**
 * Signaculum's `api_keys` persistence for qiick/laravel-api-keys' ApiKeysEraser
 * (ApiKeyErasureRepositoryContract), bound for ErasureOrchestratorService only. Same shape as
 * Excubia's adapter (excubia-app #551), the reference of the fleet erasure standard.
 *
 * Owned keys are the ones the user is the owner of (`owner_id`, the admin a key acts as; the
 * owner principal is the instance service principal), or whose UUID is in the trusted snapshot.
 * `anonymise` (Signaculum's mode) keeps them as inert rows: revoked, their token material
 * replaced, a new UUID, every free-text, usage and restriction column cleared. They stay on the
 * user's tombstone row (`owner_id` is RESTRICT, so audit links survive). `delete` removes them.
 * Other people's keys lose the person's attribution (`created_by`, `revoked_by`) and any
 * identifier in their free text. Query-builder writes only: no model event and no activity entry
 * carries the old values.
 */
final class ApiKeyErasureRepositoryService implements ApiKeyErasureRepositoryContract
{
    private const ERASED_TEXT = '[erased]';

    public function connection(): Connection
    {
        return DB::connection((new ApiKey)->getConnectionName());
    }

    /**
     * @return array<string, int|string>
     */
    public function keyIdsFromSnapshot(#[SensitiveParameter] string $userPublicId, #[SensitiveParameter] ?string $organisationId = null): array
    {
        if ($organisationId !== null) {
            // Signaculum's resumable erasure requests cover the whole account.
            return [];
        }

        $openRequests = ErasureRequest::query()
            ->whereIn('status', [ErasureRequest::STATUS_PENDING, ErasureRequest::STATUS_RUNNING, ErasureRequest::STATUS_FAILED])
            ->whereNotNull('subject')
            ->get();

        foreach ($openRequests as $openRequest) {
            try {
                $subject = $openRequest->readSubject();
            } catch (DecryptException) {
                continue;
            }

            if ($subject !== null && $subject['userPublicId'] === $userPublicId) {
                return $subject['apiKeyIdsByPublicId'];
            }
        }

        return [];
    }

    /**
     * @param  list<string>  $publicIds
     * @param  list<string>  $identifiers
     * @return array{deleted: int, anonymised: int, keyIdsByPublicId: array<string, int|string>}
     */
    public function eraseForUser(
        string $userId,
        #[SensitiveParameter] string $userPublicId,
        string $mode,
        #[SensitiveParameter] array $publicIds,
        #[SensitiveParameter] array $identifiers,
        bool $isDryRun,
        ?string $organisationId = null,
    ): array {
        $boundary = $this->connection()->table('api_keys');

        if ($organisationId !== null) {
            $boundary->where('organisation_id', $organisationId);
        }

        $ownedKeys = fn (): Builder => (clone $boundary)->where(fn (Builder $keys) => $keys
            ->where('owner_id', $userId)
            ->orWhereIn('public_id', $publicIds));
        /** @var array<string, int|string> $keyIdsByPublicId */
        $keyIdsByPublicId = $ownedKeys()->pluck('id', 'public_id')->all();
        $ownedIds = array_values($keyIdsByPublicId);
        // Not yet a tombstone: the persisted state decides, never the name alone (an owner may
        // have named a key `[erased]`). A rotated UUID is part of it, so a key still carrying a
        // snapshot UUID is anonymised whatever else it looks like.
        $notYetErased = fn (): Builder => $ownedKeys()->where(fn (Builder $keys) => $keys
            ->whereIn('public_id', $publicIds)
            ->orWhere('name', '!=', self::ERASED_TEXT)
            ->orWhereNull('revoked_at')
            ->orWhereNotNull('description')
            ->orWhereNotNull('previous_key_hash')
            ->orWhereNotNull('created_by')
            ->orWhereNotNull('revoked_by')
            ->orWhereNotNull('ip_allowlist')
            ->orWhereNotNull('restrictions')
            ->orWhereNotNull('metadata')
            ->orWhereNotNull('last_used_ip')
            ->orWhereNotNull('last_used_user_agent')
            ->orWhereNotNull('revocation_note')
            ->orWhereNotNull('expiry_notice_claim_token')
            ->orWhereNotNull('ceiling_principal_id'));
        $ownedToChange = $mode === ApiKeysEraser::DELETE ? count($ownedIds) : $notYetErased()->count();
        $attributed = (clone $boundary)->whereNotIn('id', $ownedIds)
            ->where(fn (Builder $keys) => $keys->where('created_by', $userId)->orWhere('revoked_by', $userId))
            ->pluck('id')
            ->all();
        $textMatches = $this->freeTextMatches(clone $boundary, $ownedIds, $identifiers);
        $anonymisedOthers = count(array_unique([...$attributed, ...array_keys($textMatches)]));

        if ($isDryRun) {
            return [
                'deleted' => $mode === ApiKeysEraser::DELETE ? $ownedToChange : 0,
                'anonymised' => ($mode === ApiKeysEraser::DELETE ? 0 : $ownedToChange) + $anonymisedOthers,
                'keyIdsByPublicId' => $keyIdsByPublicId,
            ];
        }

        (clone $boundary)->whereIn('id', $attributed)->where('created_by', $userId)->update(['created_by' => null]);
        (clone $boundary)->whereIn('id', $attributed)->where('revoked_by', $userId)->update(['revoked_by' => null]);

        foreach ($textMatches as $keyId => $scrubbedColumns) {
            (clone $boundary)->where('id', $keyId)->update($scrubbedColumns);
        }

        if ($mode === ApiKeysEraser::DELETE) {
            (clone $boundary)->whereIn('id', $ownedIds)->delete();

            return ['deleted' => $ownedToChange, 'anonymised' => $anonymisedOthers, 'keyIdsByPublicId' => $keyIdsByPublicId];
        }

        // Row by row: each key gets its own new UUID and unusable hash (both are unique).
        foreach ($notYetErased()->pluck('id') as $ownedId) {
            (clone $boundary)->where('id', $ownedId)->update([
                'public_id' => (string) Str::uuid7(),
                'name' => self::ERASED_TEXT,
                'description' => null,
                'key_hash' => hash('sha256', Str::random(64)),
                'previous_key_prefix' => null,
                'previous_key_hash' => null,
                'previous_key_valid_until' => null,
                'created_by' => null,
                'ceiling_principal_id' => null,
                'ip_allowlist' => null,
                'restrictions' => null,
                'metadata' => null,
                'expiry_notice_claimed_at' => null,
                'expiry_notice_claim_token' => null,
                'last_used_ip' => null,
                'last_used_user_agent' => null,
                'exposure_source' => null,
                'revoked_at' => (clone $boundary)->where('id', $ownedId)->value('revoked_at') ?? now(),
                'revocation_reason' => ApiKeyRevocationReasonEnum::Owner->value,
                'revoked_by' => null,
                'revocation_note' => null,
            ]);
        }

        return ['deleted' => 0, 'anonymised' => $ownedToChange + $anonymisedOthers, 'keyIdsByPublicId' => $keyIdsByPublicId];
    }

    /**
     * Other people's keys whose name, description or revocation note holds an identifier, with
     * the scrubbed values to write.
     *
     * @param  list<int|string>  $ownedIds
     * @param  list<string>  $identifiers
     * @return array<int|string, array<string, string>>
     */
    private function freeTextMatches(Builder $boundary, array $ownedIds, array $identifiers): array
    {
        if ($identifiers === []) {
            return [];
        }

        $matches = [];
        $keys = $boundary->whereNotIn('id', $ownedIds)->get(['id', 'name', 'description', 'revocation_note']);

        foreach ($keys as $key) {
            $scrubbedColumns = [];

            foreach (['name', 'description', 'revocation_note'] as $column) {
                $value = $key->{$column};

                if (is_string($value) && Str::contains($value, $identifiers, ignoreCase: true)) {
                    $scrubbedColumns[$column] = str_ireplace($identifiers, self::ERASED_TEXT, $value);
                }
            }

            if ($scrubbedColumns !== []) {
                $matches[$key->id] = $scrubbedColumns;
            }
        }

        return $matches;
    }
}
