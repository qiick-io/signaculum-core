<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use App\Models\User;
use Illuminate\Http\Request;
use Qiick\Access\Data\StepUpActionData;
use Qiick\Access\Data\StepUpFactorRecoveryData;
use Qiick\Access\Data\StepUpFactorsData;
use Qiick\Access\Data\StepUpSignInRecoveryReceiptData;

/** Recovery assurance applies to the lost factor and its replacement ceremony. */
final readonly class FactorRecoveryService
{
    private const string SIGN_IN = 'identity_confirmation.recovery_sign_in';

    public function recordSignIn(Request $request, User $user, StepUpFactorsData $factors): void
    {
        $request->session()->put([
            SignaculumStepUpService::RECOVERED_SESSION => true,
            self::SIGN_IN => [
                'id' => bin2hex(random_bytes(32)),
                'user' => $user->id,
                'version' => $factors->credentialVersion,
                'verified_at' => now()->getTimestamp(),
            ],
        ]);
    }

    public function policy(Request $request, StepUpActionData $action, StepUpFactorsData $factors): ?StepUpFactorRecoveryData
    {
        if (! $this->isReplacementAction($action)) {
            return null;
        }

        $receipt = $request->session()->get(self::SIGN_IN);

        return new StepUpFactorRecoveryData(
            canConfirm: $this->canRecover($action, $factors),
            replacementPurpose: match ($action->purpose) {
                'passkey.destroy' => 'passkey.registration-options',
                'two-factor.disable' => 'two-factor.enable',
                default => null,
            },
            isPreflight: $request->routeIs('passkey.registration-options') && $request->header('X-Step-Up-Preflight') === '1',
            receipt: is_array($receipt) ? new StepUpSignInRecoveryReceiptData(
                $receipt['id'], $receipt['user'], $receipt['version'], $receipt['verified_at'],
            ) : null,
        );
    }

    public function isReplacementAction(StepUpActionData $action): bool
    {
        return in_array($action->purpose, ['passkey.destroy', 'passkey.registration-options', 'two-factor.disable', 'two-factor.enable'], true);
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
