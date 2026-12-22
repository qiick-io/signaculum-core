<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Qiick\Access\Contracts\StepUpProductContract;
use Qiick\Access\Data\StepUpActionData;
use Qiick\Access\Data\StepUpConfirmationData;
use Qiick\Access\Data\StepUpFactorsData;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Access\StepUp\StepUpRateLimitService;
use Qiick\Access\StepUp\StepUpService;
use Qiick\Access\StepUp\StepUpSessionService;
use Qiick\Access\StepUp\StepUpStateService;
use Qiick\Access\StepUp\StepUpStoreService;
use Symfony\Component\HttpFoundation\Response;

/** Recovery assurance applies to the lost factor and its replacement ceremony. */
final readonly class FactorRecoveryService
{
    private const string SIGN_IN = 'identity_confirmation.recovery_sign_in';

    private const string PROOF_PREFIX = 'factor-recovery-';

    public function __construct(
        private StepUpProductContract $product,
        private StepUpSessionService $sessions,
        private StepUpStoreService $store,
        private StepUpRateLimitService $rateLimit,
    ) {}

    public function recordSignIn(Request $request, User $user): void
    {
        $request->session()->put([
            SignaculumStepUpService::RECOVERED_SESSION => true,
            self::SIGN_IN => [
                'id' => bin2hex(random_bytes(32)),
                'user' => $user->id,
                'version' => $this->product->factors($request, $user)->credentialVersion,
                'verified_at' => now()->getTimestamp(),
            ],
        ]);
    }

    public function canOffer(Request $request, User $user, StepUpActionData $action): bool
    {
        if (! in_array($action->purpose, ['passkey.destroy', 'passkey.registration-options', 'two-factor.disable'], true)) {
            return false;
        }

        $factors = $this->product->factors($request, $user);

        return $factors->hasRecoveryCode && $this->canRecover($action, $factors);
    }

    /** @return array{proof: string, method: string, expires_at: int} */
    public function confirm(Request $request, string $context, #[\SensitiveParameter] string $code): array
    {
        $session = $this->sessions->resolve($request);
        abort_if($session === null, 403);
        abort_unless($this->rateLimit->allows($request, $session->userId, isVerify: true), 429);

        $result = $this->store->write($session->userId, function (StepUpStateService $state) use ($session, $request, $context, $code): ?array {
            $action = $this->product->action($request, $session->user, $context);
            abort_if($state->get($session->prefix.'terminated') === true || $action === null
                || ! $this->canRecover($action, $this->product->factors($request, $session->user)), 403);

            if (! $this->product->consumeRecoveryCode($session->user, $code)) {
                $this->product->audit($request, 'recovery.invalid_code', StepUpMethodEnum::RecoveryCode);

                return null;
            }

            $proof = self::PROOF_PREFIX.bin2hex(random_bytes(32));
            $verifiedAt = now()->getTimestamp();
            $state->put($session->prefix.'proof:'.hash('sha256', $proof), new StepUpConfirmationData(
                StepUpMethodEnum::RecoveryCode,
                $this->product->factors($request, $session->user)->credentialVersion,
                $verifiedAt,
                $action,
            ), $verifiedAt + StepUpService::FRESHNESS);
            $this->product->audit($request, 'recovery.verified', StepUpMethodEnum::RecoveryCode);

            return ['proof' => $proof, 'method' => StepUpMethodEnum::RecoveryCode->value, 'expires_at' => $verifiedAt + StepUpService::FRESHNESS];
        });

        abort_if($result === null, 422);

        return $result;
    }

    /** @param Closure(StepUpConfirmationData): Response $mutation */
    public function consume(Request $request, User $user, StepUpActionData $action, Closure $mutation): ?Response
    {
        if (! in_array($action->purpose, ['passkey.destroy', 'passkey.registration-options', 'two-factor.disable', 'two-factor.enable'], true)) {
            return null;
        }

        $session = $this->sessions->resolve($request);
        if ($session === null) {
            return null;
        }

        return $this->store->write($session->userId, function (StepUpStateService $state) use ($session, $request, $user, $action, $mutation): ?Response {
            abort_if($state->get($session->prefix.'terminated') === true, 403);
            $factors = $this->product->factors($request, $user);
            $proof = $request->header('X-Step-Up-Proof');
            $receipt = $request->session()->get(self::SIGN_IN);
            $continuationKey = $session->prefix.'factor-replacement:'.$action->purpose;
            $continuation = $state->get($continuationKey);

            if (is_string($proof) && str_starts_with($proof, self::PROOF_PREFIX)) {
                $key = $session->prefix.'proof:'.hash('sha256', $proof);
                $confirmation = $state->get($key);
                if (! $confirmation instanceof StepUpConfirmationData || ! $confirmation->action->matches($action)
                    || $confirmation->version !== $factors->credentialVersion || ! $this->canRecover($action, $factors)) {
                    return null;
                }
                $verifiedAt = $confirmation->verifiedAt;
            } elseif (is_array($continuation) && $continuation['version'] === $factors->credentialVersion) {
                $key = $continuationKey;
                $verifiedAt = $continuation['verified_at'];
            } elseif ($this->canRecover($action, $factors) && is_array($receipt) && $receipt['user'] === $user->id
                && $receipt['version'] === $factors->credentialVersion) {
                $key = 'factor-recovery-used:'.hash('sha256', $receipt['id']);
                if ($state->get($key) === true) {
                    return null;
                }
                $verifiedAt = $receipt['verified_at'];
            } else {
                return null;
            }

            $expires = $verifiedAt + StepUpService::FRESHNESS;
            if ($verifiedAt > now()->getTimestamp() || $expires <= now()->getTimestamp()) {
                return null;
            }

            // The browser checks eligibility before handing enrollment to the passkey library.
            if ($request->routeIs('passkey.registration-options') && $request->header('X-Step-Up-Preflight') === '1') {
                return response()->noContent()->header('Cache-Control', 'no-store');
            }

            $state->put($key, true, $expires);
            $response = $mutation(new StepUpConfirmationData(
                StepUpMethodEnum::RecoveryCode, $factors->credentialVersion, $verifiedAt, $action,
            ));

            $replacement = match ($action->purpose) {
                'passkey.destroy' => 'passkey.registration-options',
                'two-factor.disable' => 'two-factor.enable',
                default => null,
            };
            if ($replacement !== null && ($response->isSuccessful() || $response->isRedirection())) {
                $updated = $this->product->factors($request, $user);
                if ($updated->credentialVersion !== $factors->credentialVersion) {
                    $state->put($session->prefix.'factor-replacement:'.$replacement, [
                        'version' => $updated->credentialVersion,
                        'verified_at' => $verifiedAt,
                    ], $expires);
                }
            }

            $this->product->audit($request, 'recovery.factor_action', StepUpMethodEnum::RecoveryCode);

            return $response;
        });
    }

    public function restored(Request $request): void
    {
        $request->session()->forget([SignaculumStepUpService::RECOVERED_SESSION, self::SIGN_IN]);
    }

    private function canRecover(StepUpActionData $action, StepUpFactorsData $factors): bool
    {
        return match ($action->purpose) {
            'passkey.registration-options' => $factors->passkeyIds !== [],
            'passkey.destroy' => $factors->passkeyIds !== [] && $factors->hasTotp,
            'two-factor.disable' => $factors->hasTotp,
            default => false,
        };
    }
}
