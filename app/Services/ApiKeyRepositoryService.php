<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ApiKey;
use Illuminate\Support\Facades\DB;
use Qiick\ApiKeys\Contracts\ApiKeyRecordContract;
use Qiick\ApiKeys\Contracts\ApiKeyRepositoryContract;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\ApiKeys\ExpiryNoticeClaimSqlService;

/**
 * Signaculum's `api_keys` table behind qiick/laravel-api-keys' {@see ApiKeyRepositoryContract}: the
 * package verifies tokens and runs the expiry notices, the product owns the rows.
 *
 * Side effects: `recordUsage()` writes `last_used_*` without touching `updated_at` (quiet save,
 * so no activity entry); the expiry methods write the claim lease and the notified stamp with
 * the package's compare-and-set statements, bound to the run's claim token and the selected expiry.
 */
final class ApiKeyRepositoryService implements ApiKeyRepositoryContract
{
    /**
     * Only offer candidates allowed from the request IP. Omitted candidates share the package's
     * invalid-token response and failure budget with unknown prefixes, including retired ones.
     *
     * @return iterable<ApiKeyRecordContract>
     */
    public function findCandidatesByPrefix(#[\SensitiveParameter] string $keyPrefix): iterable
    {
        $clientIp = request()->ip();

        return ApiKey::query()
            ->where('key_prefix', $keyPrefix)
            ->orWhere('previous_key_prefix', $keyPrefix)
            ->get()
            ->filter(fn (ApiKey $apiKey): bool => $apiKey->allowsIp($clientIp))
            ->load(['ownerPrincipal', 'creator']);
    }

    /** The organisation every key with this public prefix is bound to; null for installation keys and when they differ. */
    public function organisationForPrefix(#[\SensitiveParameter] string $keyPrefix): ?string
    {
        $organisationIds = ApiKey::query()
            ->where('key_prefix', $keyPrefix)
            ->orWhere('previous_key_prefix', $keyPrefix)
            ->distinct()->limit(2)->pluck('organisation_id');
        $organisationId = $organisationIds->count() === 1 ? $organisationIds->first() : null;

        return is_string($organisationId) ? $organisationId : null;
    }

    public function findByPublicId(string $publicId): ?ApiKeyRecordContract
    {
        return ApiKey::query()->where('public_id', $publicId)->first();
    }

    public function recordUsage(ApiKeyRecordContract $record, ?string $ip, ?string $userAgent, \DateTimeImmutable $usedAt): void
    {
        ApiKey::query()->whereKey($record->id())->firstOrFail()->forceFill([
            'last_used_at' => $usedAt,
            'last_used_ip' => $ip,
            'last_used_user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 512),
        ])->saveQuietly();
    }

    /**
     * Keys still to expire inside the notice window: one that has already expired cannot be
     * rotated any more, so an "expires soon" notice would only mislead.
     *
     * @return iterable<ApiKeyRecordContract>
     */
    public function expiringUnnotified(\DateTimeImmutable $from, \DateTimeImmutable $until): iterable
    {
        return ApiKey::query()
            ->with(['owner', 'creator'])
            ->where('credential_kind', CredentialKindEnum::ApiKey->value)
            ->whereNull('revoked_at')
            ->whereNull('expiry_notified_at')
            ->where('expires_at', '>', $from)
            ->where('expires_at', '<=', $until)
            ->lazyById();
    }

    public function claimExpiryNotice(ApiKeyRecordContract $record, \DateTimeImmutable $now, int $leaseSeconds, string $claimToken): bool
    {
        $leaseCutoff = $now->sub(new \DateInterval('PT'.$leaseSeconds.'S'));

        return DB::update(ExpiryNoticeClaimSqlService::claim(), [
            self::stored($now),
            $claimToken,
            $record->publicId(),
            ...self::selectedExpiryWindow($record),
            self::stored($leaseCutoff),
        ]) === 1;
    }

    public function markExpiryNotified(ApiKeyRecordContract $record, \DateTimeImmutable $notifiedAt, string $claimToken): bool
    {
        return DB::update(ExpiryNoticeClaimSqlService::markNotified(), [
            self::stored($notifiedAt),
            $record->publicId(),
            ...self::selectedExpiryWindow($record),
            $claimToken,
        ]) === 1;
    }

    public function releaseExpiryNotice(ApiKeyRecordContract $record, string $claimToken): void
    {
        DB::update(ExpiryNoticeClaimSqlService::release(), [$record->publicId(), ...self::selectedExpiryWindow($record), $claimToken]);
    }

    /**
     * Signaculum never issued a legacy token format.
     *
     * @return iterable<ApiKeyRecordContract>
     */
    public function findActiveLegacy(): iterable
    {
        return ApiKey::query()->where('token_version', 0)->whereNull('revoked_at')->lazyById();
    }

    /**
     * The package's `expires_at` bounds for the expiry the record was selected with: a rotation
     * in between moves the expiry, so the old run can no longer claim, stamp or release the row.
     * Every Signaculum key has an expiry (`expires_at` is NOT NULL).
     *
     * @return array{0: string, 1: string}
     */
    private static function selectedExpiryWindow(ApiKeyRecordContract $record): array
    {
        [$expiresFrom, $expiresUntil] = ExpiryNoticeClaimSqlService::expiryWindow($record->expiresAt() ?? new \DateTimeImmutable('@0'));

        return [self::stored($expiresFrom), self::stored($expiresUntil)];
    }

    /**
     * The format the offset-free UTC `datetime` columns store.
     */
    private static function stored(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
