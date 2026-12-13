<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\IssuedApiKeyData;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\ApiKeyLifetimeService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Qiick\ApiKeys\Contracts\ClockContract;
use Qiick\ApiKeys\RotationService;
use Qiick\ApiKeys\TokenCodecService;

/**
 * Issues a new secret for an existing key: same row, `public_id`, `key_prefix`, scopes and audit
 * trail. The replaced secret keeps working until `previous_key_valid_until`
 * (`api.key_rotation_grace_hours`), so an integration can switch without downtime.
 *
 * Rotation never changes what a key may do, and a revoked or expired key cannot be rotated back
 * to life. It sets a new expiry within the maximum lifetime counted from the rotation
 * ({@see ApiKeyLifetimeService}), so rotating never extends a key past that bound.
 *
 * Side effects: updates the row inside a transaction holding a row lock, and writes a `rotated`
 * entry in the `api-keys` activity log, caused by the actor.
 */
final class RotateApiKeyAction
{
    public function __construct(
        private readonly RotationService $rotationService,
        private readonly TokenCodecService $tokenCodec,
        private readonly ClockContract $clock,
        private readonly ApiKeyLifetimeService $apiKeyLifetimeService,
    ) {}

    /**
     * @throws AuthorizationException when the actor may not rotate this key, or it is no longer active
     * @throws InvalidArgumentException when the new expiry is not in the future or past the maximum lifetime
     */
    public function execute(ApiKey $apiKey, User $actor, CarbonImmutable $expiresAt): IssuedApiKeyData
    {
        Gate::forUser($actor)->authorize('update', $apiKey);

        $rotatedAt = CarbonImmutable::now();
        $expiresAt = $this->apiKeyLifetimeService->allowedExpiry($expiresAt, $rotatedAt);

        return DB::transaction(function () use ($apiKey, $actor, $expiresAt): IssuedApiKeyData {
            // Re-read under a lock so a concurrent revoke or rotation is seen, not overwritten.
            $lockedApiKey = ApiKey::query()->lockForUpdate()->whereKey($apiKey->getKey())->firstOrFail();

            Gate::forUser($actor)->authorize('update', $lockedApiKey);

            $isGraceAllowed = self::isDigestValidForAlgorithm($lockedApiKey->key_hash, $lockedApiKey->hash_algorithm);

            $rotation = $this->rotationService->rotate(
                $lockedApiKey,
                $this->tokenCodec,
                $this->clock,
                RotationService::normalizeGraceHours(config('api-keys.rotation_grace_hours'), $this->rotationService->maxGraceHours()),
                $expiresAt->toDateTimeImmutable(),
            );

            // The package's contract: write every field the rotation returns, unconditionally.
            // A new expiry earns a new expiry notice, so the notice stamps are cleared too.
            $lockedApiKey->forceFill([
                'key_prefix' => $rotation->newKeyPrefix,
                'key_hash' => $rotation->newKeyHash,
                'token_version' => $rotation->tokenVersion,
                'hash_algorithm' => $rotation->hashAlgorithm,
                'previous_key_prefix' => $isGraceAllowed ? $rotation->previousKeyPrefix : null,
                'previous_key_hash' => $isGraceAllowed ? $rotation->previousKeyHash : null,
                'previous_key_valid_until' => $isGraceAllowed ? $rotation->previousKeyValidUntil : null,
                'last_rotated_at' => $rotation->lastRotatedAt,
                'expires_at' => $expiresAt,
                'expiry_notified_at' => null,
                'expiry_notice_claimed_at' => null,
                'expiry_notice_claim_token' => null,
            ])->save();

            activity('api-keys')
                ->causedBy($actor)
                ->performedOn($lockedApiKey)
                ->event('rotated')
                ->withProperties([
                    'name' => $lockedApiKey->name,
                    'scopes' => $lockedApiKey->scopes,
                    'previous_key_valid_until' => $rotation->previousKeyValidUntil?->format(DATE_ATOM),
                    'expires_at' => $expiresAt->toIso8601String(),
                ])
                ->log('API key rotated');

            return new IssuedApiKeyData($lockedApiKey, $rotation->newPlainText);
        });
    }

    /**
     * Whether `TokenCodecService::match()` can accept the current digest under the row's
     * `hash_algorithm`. The package moves the digest into the grace slot and verifies it there by
     * its own tag, ignoring `hash_algorithm`, so a secret rejected today because the metadata does
     * not fit its digest would start working as the previous secret. Such a row rotates without grace.
     */
    private static function isDigestValidForAlgorithm(string $digest, string $algorithm): bool
    {
        if (! in_array($algorithm, TokenCodecService::SUPPORTED_HASH_ALGORITHMS, true)) {
            return false;
        }

        $hexPattern = '[0-9a-f]{'.strlen(hash($algorithm, '')).'}';

        if (preg_match('/\\A\\$'.$algorithm.'\\$v=1\\$'.$hexPattern.'\\z/', $digest) === 1) {
            return true;
        }

        // Bare hex is the legacy SHA-256 form only.
        return $algorithm === TokenCodecService::DEFAULT_HASH_ALGORITHM && preg_match('/\\A'.$hexPattern.'\\z/', $digest) === 1;
    }
}
