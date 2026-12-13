<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ApiKeyScopeEnum;
use App\Services\ApiKeyScopeVocabularyService;
use App\Traits\LogsApplicationActivityTrait;
use App\Traits\RejectsInvalidUuidRouteKeysTrait;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Qiick\ApiKeys\Contracts\ApiKeyRecordContract;
use Qiick\ApiKeys\Enums\ApiKeyRevocationReasonEnum;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\ApiKeys\IpAllowlistService;
use Qiick\ApiKeys\ScopeData;
use Qiick\ApiKeys\ScopeSetData;
use Spatie\Activitylog\Support\LogOptions;

use function Illuminate\Support\defer;

/**
 * Admin REST API key, on the column contract of qiick/laravel-api-keys
 * (`docs/reference-schema.md`): looked up by its public `key_prefix`, the full token stored only
 * as a SHA-256 hash, and the secret replaced by the last rotation kept in `previous_key_hash`
 * until `previous_key_valid_until`. The package's `TokenCodec` issues and verifies tokens; this
 * model is the product-owned {@see ApiKeyRecordContract} it reads. The plain-text token is never an
 * attribute.
 *
 * Nothing is mass assignable: every write names its columns through `forceFill()` in an action,
 * so a request payload can never reach a hash, an owner or an expiry by accident.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property string|null $description
 * @property string $key_prefix
 * @property string $key_hash
 * @property int $token_version
 * @property string $hash_algorithm
 * @property string|null $previous_key_prefix
 * @property string|null $previous_key_hash
 * @property Carbon|null $previous_key_valid_until
 * @property string|null $organisation_id
 * @property string|null $ceiling_principal_id
 * @property int $ceiling_version
 * @property string $credential_kind
 * @property string|null $oauth_client_id
 * @property int $owner_id
 * @property string $owner_principal_id
 * @property int|null $created_by
 * @property list<string>|null $scopes
 * @property list<string>|null $ip_allowlist
 * @property array<string, mixed>|null $restrictions
 * @property int|null $rate_limit_per_minute
 * @property int|null $rate_limit_per_day
 * @property int|null $rate_limit_per_month
 * @property array<string, mixed>|null $metadata
 * @property Carbon $expires_at
 * @property Carbon|null $expiry_notified_at
 * @property Carbon|null $expiry_notice_claimed_at
 * @property string|null $expiry_notice_claim_token
 * @property Carbon|null $last_used_at
 * @property string|null $last_used_ip
 * @property string|null $last_used_user_agent
 * @property Carbon|null $last_rotated_at
 * @property Carbon|null $exposed_at
 * @property string|null $exposure_source
 * @property Carbon|null $revoked_at
 * @property int|null $revoked_by
 * @property string|null $revocation_reason
 * @property string|null $revocation_note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Hidden(['key_hash', 'previous_key_hash', 'expiry_notice_claim_token'])]
class ApiKey extends Model implements ApiKeyRecordContract
{
    use HasUuids, LogsApplicationActivityTrait, RejectsInvalidUuidRouteKeysTrait;

    /** One malformed-allowlist report per key per hour is enough to act on and cannot flood the log. */
    private const int STORED_ALLOWLIST_REPORT_INTERVAL_SECONDS = 3600;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * Fleet principal that owns the key (the singleton `instance_service` for Admin API keys).
     *
     * @return BelongsTo<Principal, $this>
     */
    public function ownerPrincipal(): BelongsTo
    {
        return $this->belongsTo(Principal::class, 'owner_principal_id');
    }

    /**
     * Who issued the key; kept apart from {@see ownerPrincipal()}.
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isExpired(): bool
    {
        return ! $this->expires_at->isFuture();
    }

    public function isActive(): bool
    {
        return ! $this->isRevoked() && ! $this->isExpired();
    }

    /**
     * The stored scopes parsed fail-closed against this product's vocabulary, highest per
     * resource; empty when they do not parse (missing, malformed or no longer known): such a key
     * may do nothing.
     */
    public function grantedScopes(): ScopeSetData
    {
        return ScopeSetData::parseStored($this->getAttribute('scopes'), app(ApiKeyScopeVocabularyService::class));
    }

    /**
     * `write` implies `read` on the same resource ({@see ScopeData::satisfies()}).
     */
    public function hasScope(ApiKeyScopeEnum|string $scope): bool
    {
        $requiredScope = ScopeData::tryFromString($scope instanceof ApiKeyScopeEnum ? $scope->value : $scope);

        return $requiredScope !== null && $this->grantedScopes()->allows($requiredScope);
    }

    /**
     * The package's allowlist rule on the stored JSON (qiick/laravel-api-keys 0.3.0-beta.3): SQL
     * NULL or an empty list allows every address; anything else must be a list of valid entries,
     * so a JSON `null`, an object (`{}` included) or a value that does not parse allows none.
     *
     * The repository drops a refused key before the package sees it, so the package's stored-data
     * diagnostic cannot fire: a stored value that is not a JSON list is reported here, in the
     * package's words, so operators learn why the key is refused. The report runs after the
     * response and at most once per key per hour, so a request for a key with a malformed
     * allowlist does no logging work before it is answered.
     */
    public function allowsIp(?string $ipAddress): bool
    {
        $storedAllowlist = $this->rawIpAllowlist();

        if ($storedAllowlist === null) {
            return true;
        }

        try {
            // Objects stay objects here, so `{}` is not mistaken for an empty list.
            $allowlist = is_string($storedAllowlist) ? json_decode($storedAllowlist, false, flags: JSON_THROW_ON_ERROR) : $storedAllowlist;
        } catch (\JsonException $exception) {
            $this->reportStoredAllowlistLater('is not valid JSON', $exception);

            return false;
        }

        if (! is_array($allowlist)) {
            $this->reportStoredAllowlistLater($allowlist === null ? 'is JSON null; only SQL NULL means no restriction' : 'is not a JSON list');

            return false;
        }

        return app(IpAllowlistService::class)->allows($ipAddress, $allowlist);
    }

    /** Deferred even for a refused (4xx) response, and throttled per key through the cache. */
    private function reportStoredAllowlistLater(string $problem, ?\Throwable $previous = null): void
    {
        $publicId = $this->publicId();

        defer(function () use ($publicId, $problem, $previous): void {
            if (Cache::add("api-keys:ip-allowlist-diagnostic:{$publicId}", true, self::STORED_ALLOWLIST_REPORT_INTERVAL_SECONDS)) {
                report(new \UnexpectedValueException(
                    "The stored ip_allowlist of API key {$publicId} {$problem}: the key is denied.",
                    previous: $previous,
                ));
            }
        }, always: true);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return $this->applicationActivityLogOptions()
            ->logExcept(['key_hash', 'previous_key_hash', 'expiry_notice_claim_token']);
    }

    public function id(): string|int
    {
        return (int) $this->getKey();
    }

    public function publicId(): string
    {
        return $this->public_id;
    }

    public function keyPrefix(): string
    {
        return $this->key_prefix;
    }

    public function keyHash(): string
    {
        return $this->key_hash;
    }

    public function tokenVersion(): int
    {
        return $this->token_version;
    }

    public function hashAlgorithm(): string
    {
        return $this->hash_algorithm;
    }

    public function previousKeyPrefix(): ?string
    {
        return $this->previous_key_prefix;
    }

    public function previousKeyHash(): ?string
    {
        return $this->previous_key_hash;
    }

    public function previousKeyValidUntil(): ?\DateTimeImmutable
    {
        return $this->previous_key_valid_until?->toDateTimeImmutable();
    }

    public function credentialKind(): CredentialKindEnum
    {
        // An unknown stored value reads as an OAuth grant, which the authenticator refuses.
        return CredentialKindEnum::tryFrom($this->credential_kind) ?? CredentialKindEnum::OauthGrant;
    }

    public function oauthClientId(): ?string
    {
        return $this->oauth_client_id;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function description(): ?string
    {
        return $this->description;
    }

    /**
     * @return array<string, mixed>
     */
    public function metadata(): array
    {
        return $this->metadata ?? [];
    }

    /**
     * The JSON columns as stored (qiick/laravel-api-keys 0.3.0-beta.2): the package decodes them
     * and fails closed on a value that is not valid JSON, which the `array` cast would read as null.
     */
    public function rawScopes(): mixed
    {
        return $this->getRawOriginal('scopes');
    }

    public function rawIpAllowlist(): mixed
    {
        return $this->getRawOriginal('ip_allowlist');
    }

    public function rawRestrictions(): mixed
    {
        return $this->getRawOriginal('restrictions');
    }

    /**
     * A stored limit of zero or less is not "unlimited": it falls back to
     * `api-keys.default_rate_limit_per_minute`, so a bad value never removes the limit.
     */
    public function rateLimitPerMinute(): ?int
    {
        return $this->rate_limit_per_minute !== null && $this->rate_limit_per_minute > 0 ? $this->rate_limit_per_minute : null;
    }

    public function rateLimitPerDay(): ?int
    {
        return $this->rate_limit_per_day;
    }

    public function rateLimitPerMonth(): ?int
    {
        return $this->rate_limit_per_month;
    }

    public function expiresAt(): ?\DateTimeImmutable
    {
        return $this->expires_at->toDateTimeImmutable();
    }

    public function expiryNotifiedAt(): ?\DateTimeImmutable
    {
        return $this->expiry_notified_at?->toDateTimeImmutable();
    }

    public function expiryNoticeClaimedAt(): ?\DateTimeImmutable
    {
        return $this->expiry_notice_claimed_at?->toDateTimeImmutable();
    }

    public function revokedAt(): ?\DateTimeImmutable
    {
        return $this->revoked_at?->toDateTimeImmutable();
    }

    public function revokedByIdentifier(): string|int|null
    {
        return $this->revoked_by;
    }

    public function revocationReason(): ?ApiKeyRevocationReasonEnum
    {
        return $this->revocation_reason === null ? null : ApiKeyRevocationReasonEnum::tryFrom($this->revocation_reason);
    }

    public function revocationNote(): ?string
    {
        return $this->revocation_note;
    }

    public function exposedAt(): ?\DateTimeImmutable
    {
        return $this->exposed_at?->toDateTimeImmutable();
    }

    public function exposureSource(): ?string
    {
        return $this->exposure_source;
    }

    public function lastRotatedAt(): ?\DateTimeImmutable
    {
        return $this->last_rotated_at?->toDateTimeImmutable();
    }

    public function organisationId(): ?string
    {
        return $this->organisation_id;
    }

    public function ceilingPrincipalId(): ?string
    {
        return $this->ceiling_principal_id;
    }

    public function ownerIdentifier(): string|int|null
    {
        return $this->owner_id;
    }

    public function ownerPrincipalIdentifier(): ?string
    {
        return $this->owner_principal_id;
    }

    public function ownerKind(): ?string
    {
        return $this->ownerPrincipal?->type;
    }

    public function createdByIdentifier(): string|int|null
    {
        return $this->created_by;
    }

    /**
     * @return array<string, mixed>
     */
    public function attributes(): array
    {
        return $this->attributesToArray();
    }

    public function lastUsedAt(): ?\DateTimeImmutable
    {
        return $this->last_used_at?->toDateTimeImmutable();
    }

    public function lastUsedIp(): ?string
    {
        return $this->last_used_ip;
    }

    public function lastUsedUserAgent(): ?string
    {
        return $this->last_used_user_agent;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'ip_allowlist' => 'array',
            'restrictions' => 'array',
            'metadata' => 'array',
            'token_version' => 'integer',
            'rate_limit_per_minute' => 'integer',
            'rate_limit_per_day' => 'integer',
            'rate_limit_per_month' => 'integer',
            'expires_at' => 'datetime',
            'expiry_notified_at' => 'datetime',
            'expiry_notice_claimed_at' => 'datetime',
            'last_used_at' => 'datetime',
            'last_rotated_at' => 'datetime',
            'exposed_at' => 'datetime',
            'revoked_at' => 'datetime',
            'previous_key_valid_until' => 'datetime',
        ];
    }
}
