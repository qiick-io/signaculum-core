<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\SigningKey;
use App\Services\SigningKeyService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Publish a successor for a full discovery/JWKS cache lifetime before it signs.
 * Switch the active slot and discard the old private key in one transaction.
 */
final class RotateSigningKeyAction
{
    private const int LOCK_SECONDS = 60;

    private const int LOCK_WAIT_SECONDS = 10;

    public function __construct(
        private readonly SigningKeyService $signingKeyService,
    ) {}

    public function execute(bool $shouldStage = true): SigningKey
    {
        return Cache::lock('oidc:signing-key-rotation:v1', self::LOCK_SECONDS)->block(
            self::LOCK_WAIT_SECONDS,
            fn (): SigningKey => DB::transaction(fn (): SigningKey => $this->rotate($shouldStage), attempts: 3),
        );
    }

    private function rotate(bool $shouldStage): SigningKey
    {
        $activeKey = SigningKey::query()->active()->first();
        $stagedKey = SigningKey::query()->staged()->first();
        $now = Date::now('UTC');

        if ($stagedKey?->activated_at?->lessThanOrEqualTo($now)) {
            // Validate before replacing a usable key. The DB uniqueness constraint
            // also protects the active slot if concurrent processes lose a cache lock.
            try {
                $this->signingKeyService->signingConfiguration($stagedKey);
            } catch (RuntimeException $exception) {
                // Automatic promotion preserves service until manual rotation can expose the error.
                if (! $shouldStage && $activeKey !== null) {
                    return $activeKey;
                }

                throw $exception;
            }

            $activeKey?->update(['is_active' => null, 'retired_at' => $now, 'private_key' => null]);
            $stagedKey->update(['is_active' => true]);

            return $stagedKey;
        }

        if ($activeKey !== null) {
            if (! $shouldStage) {
                return $activeKey;
            }

            if ($stagedKey !== null) {
                return $stagedKey;
            }
        }

        $material = $this->signingKeyService->generateKeyMaterial();

        return SigningKey::query()->create([
            'kid' => $material->kid,
            'algorithm' => $material->algorithm,
            'public_key' => $material->publicKeyPem,
            'private_key' => $material->privateKeyPem,
            'is_active' => $activeKey === null ? true : null,
            'activated_at' => $activeKey === null
                ? $now
                : $now->addSeconds(max(SigningKeyService::JWKS_CACHE_SECONDS, SigningKeyService::DISCOVERY_CACHE_SECONDS)),
        ]);
    }
}
