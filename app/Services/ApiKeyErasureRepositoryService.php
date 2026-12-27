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
use Qiick\ApiKeys\Contracts\ApiKeyLinkedTextErasureRepositoryContract;
use Qiick\ApiKeys\Enums\ApiKeyRevocationReasonEnum;
use Qiick\ApiKeys\Erasure\ApiKeysEraser;
use RuntimeException;
use SensitiveParameter;
use stdClass;

/**
 * Signaculum's `api_keys` persistence for qiick/laravel-api-keys' ApiKeysEraser
 * (ApiKeyLinkedTextErasureRepositoryContract), bound for ErasureOrchestratorService only. Same shape as
 * Excubia's adapter (excubia-app #551), the reference of the fleet erasure standard.
 *
 * Owned keys are the ones the user is the owner of (`owner_id`, the admin a key acts as; the
 * owner principal is the instance service principal), or whose UUID is in the trusted snapshot.
 * `anonymise` (Signaculum's mode) keeps them as inert rows: revoked, their token material
 * replaced, a new UUID, every free-text, usage and restriction column cleared. They stay on the
 * user's tombstone row (`owner_id` is RESTRICT, so audit links survive). `delete` removes them.
 * Keys linked through creation or revocation lose the person's attribution and eligible text
 * identifiers. Query-builder writes keep the old values out of model events and activity entries.
 */
final class ApiKeyErasureRepositoryService implements ApiKeyLinkedTextErasureRepositoryContract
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
     * @param  list<string>  $identifiers  verified emails and recorded IPs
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
        $keyIdsByPublicId = $ownedKeys()->lockForUpdate()->pluck('id', 'public_id')->all();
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
            ->lockForUpdate()
            ->get(['id', 'created_by', 'revoked_by', 'name', 'description', 'revocation_note', 'metadata']);
        $anonymisedOthers = $attributed->count();

        if ($isDryRun) {
            return [
                'deleted' => $mode === ApiKeysEraser::DELETE ? $ownedToChange : 0,
                'anonymised' => ($mode === ApiKeysEraser::DELETE ? 0 : $ownedToChange) + $anonymisedOthers,
                'keyIdsByPublicId' => $keyIdsByPublicId,
            ];
        }

        $pattern = $this->identifierPattern($userPublicId, $publicIds, $identifiers);

        foreach ($attributed as $key) {
            $attribution = (string) $key->created_by === $userId ? ['created_by' => null] : [];

            if ((string) $key->revoked_by === $userId) {
                $attribution += ['revoked_by' => null, 'revocation_note' => null];
            }

            (clone $boundary)->where('id', $key->id)->update($attribution + $this->redactedText($key, $pattern));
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
     * @param  list<string>  $publicIds
     * @param  list<string>  $identifiers
     */
    private function identifierPattern(string $userPublicId, array $publicIds, array $identifiers): string
    {
        $emails = array_filter($identifiers, static fn (string $identifier): bool => filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false);
        $ips = array_filter($identifiers, static fn (string $identifier): bool => filter_var($identifier, FILTER_VALIDATE_IP) !== false);
        $patterns = [$this->wholeTokenPattern([$userPublicId, ...$publicIds], '\p{L}\p{M}\p{N}_\-')];

        if ($emails !== []) {
            $patterns[] = $this->wholeTokenPattern($emails, '\p{L}\p{M}\p{N}_@!#$%&\x27*+\/=?^\x60{|}\x7e\-', hasDottedParts: true);
        }

        if ($ips !== []) {
            // A colon may join IPv6 segments, including an IPv4-mapped suffix.
            $patterns[] = $this->wholeTokenPattern($ips, '\p{L}\p{N}_%:/\-', hasDottedParts: true);
        }

        return '~'.implode('|', $patterns).'~iur';
    }

    /** @param  array<int, string>  $identifiers */
    private function wholeTokenPattern(array $identifiers, string $tokenCharacters, bool $hasDottedParts = false): string
    {
        $alternatives = array_map(static fn (string $identifier): string => preg_quote($identifier, '~'), $identifiers);

        // A dot can continue a domain or IP address, or end a sentence.
        $leadingDot = $hasDottedParts ? '(?<![\p{L}\p{M}\p{N}]\.)' : '';
        $trailingDot = $hasDottedParts ? '|\.[\p{L}\p{M}\p{N}]' : '';

        return '(?<!['.$tokenCharacters.'])'.$leadingDot.'(?:'.implode('|', $alternatives).')(?!['.$tokenCharacters.']'.$trailingDot.')';
    }

    /** @return array<string, string> */
    private function redactedText(stdClass $key, string $pattern): array
    {
        $changes = [];

        foreach (['name', 'description', 'revocation_note'] as $column) {
            if (is_string($key->{$column})) {
                $changes[$column] = $this->redact($pattern, $key->{$column});
            }
        }

        if (is_string($key->metadata)) {
            $metadata = json_decode($key->metadata, flags: JSON_THROW_ON_ERROR);
            $redacted = $this->redactMetadata($pattern, $metadata);

            if ($redacted != $metadata) {
                $changes['metadata'] = json_encode($redacted, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            }
        }

        return $changes;
    }

    private function redact(string $pattern, string $text): string
    {
        return preg_replace($pattern, '*', $text) ?? throw new RuntimeException('Erasure could not redact credential text.');
    }

    private function redactMetadata(string $pattern, mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->redactMetadata($pattern, $item), $value);
        }

        if ($value instanceof stdClass) {
            $redacted = new stdClass;

            foreach (get_object_vars($value) as $property => $item) {
                if ($this->redact($pattern, (string) $property) === (string) $property) {
                    $redacted->{$property} = $this->redactMetadata($pattern, $item);
                }
            }

            return $redacted;
        }

        return is_string($value) ? $this->redact($pattern, $value) : $value;
    }
}
