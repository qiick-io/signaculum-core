<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use App\Actions\RedeemRecoveryCodeAction;
use App\Enums\ActivityEventEnum;
use App\Models\User;
use App\Services\ImpersonationService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Laravel\Fortify\Actions\ConfirmPassword;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Support\WebAuthn;
use PragmaRX\Google2FA\Google2FA;
use Qiick\Access\Contracts\StepUpFactorRecoveryContract;
use Qiick\Access\Data\StepUpActionData;
use Qiick\Access\Data\StepUpFactorRecoveryData;
use Qiick\Access\Data\StepUpFactorsData;
use Qiick\Access\Data\StepUpIdentityData;
use Qiick\Access\Enums\StepUpMethodEnum;
use Throwable;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

/** Adapts the shared Laravel Access confirmation flow to Signaculum's local authenticators. */
final readonly class SignaculumStepUpService implements StepUpFactorRecoveryContract
{
    public const string RECOVERED_SESSION = 'identity_confirmation.recovered';

    public function __construct(
        private SignaculumStepUpActionService $actions,
        private ImpersonationService $impersonation,
        private GenerateVerificationOptions $options,
        private VerifyPasskey $passkey,
        private FactorRecoveryService $recovery,
    ) {}

    public function allowsBrowserSession(Request $request): bool
    {
        $user = $request->user('web');

        return $request->hasSession() && ! $this->impersonation->isImpersonating($request)
            && $user instanceof User && $user->is_active;
    }

    public function action(Request $request, Authenticatable $user, ?string $reference): ?StepUpActionData
    {
        if (! $user instanceof User || ! User::query()->useWritePdo()->whereKey($user->id)->where('is_active', true)->exists()) {
            return null;
        }

        return $reference === null
            ? $this->actions->forRequest($request, $user)
            : $this->actions->fromReference($request, $user, $reference);
    }

    public function factors(Request $request, Authenticatable $user): StepUpFactorsData
    {
        abort_unless($user instanceof User, 403);
        $live = User::query()->useWritePdo()->findOrFail($user->id);
        $passkeyIds = $live->passkeys()->useWritePdo()->orderBy('credential_id')->get(['credential_id'])
            ->map(static fn (Passkey $passkey): string => $passkey->credential_id)->all();
        $version = hash_hmac('sha256', serialize([
            $live->email, $live->password, $live->two_factor_secret,
            $live->two_factor_confirmed_at?->getTimestamp(), $live->two_factor_recovery_codes, $passkeyIds,
        ]), Crypt::getKey());

        return new StepUpFactorsData(
            credentialVersion: $version,
            hasPassword: $live->isLdapSourced() ? filled($live->ldap_dn) : $live->password !== null,
            hasTotp: $live->hasEnabledTwoFactorAuthentication(),
            passkeyIds: array_values($passkeyIds),
            webauthnHandle: rtrim(strtr(base64_encode($live->getPasskeyUserHandle()), '+/', '-_'), '='),
            hasRecoveryCode: ($passkeyIds !== [] || $live->hasEnabledTwoFactorAuthentication()) && $live->recoveryCodes() !== [],
            isRecoveredSession: $request->session()->get(self::RECOVERED_SESSION) === true,
            totpGeneration: $live->two_factor_secret === null ? null : hash_hmac('sha256', $live->two_factor_secret, Crypt::getKey()),
        );
    }

    public function factorRecovery(Request $request, Authenticatable $user, StepUpActionData $action): ?StepUpFactorRecoveryData
    {
        return $this->recovery->policy($request, $action, $this->factors($request, $user));
    }

    public function verifiesPassword(Authenticatable $user, #[\SensitiveParameter] string $password): bool
    {
        return $user instanceof User
            && app(ConfirmPassword::class)(Auth::guard('web'), $user, $password);
    }

    public function totpReplayUntil(Authenticatable $user, #[\SensitiveParameter] string $code): ?int
    {
        if (! $user instanceof User || ! $user->hasEnabledTwoFactorAuthentication()
            || $user->two_factor_secret === null || preg_match('/\A[0-9]{6}\z/', $code) !== 1) {
            return null;
        }

        $engine = new Google2FA;
        $window = (int) config('fortify-options.two-factor-authentication.window', $engine->getWindow());
        $seconds = $engine->getKeyRegeneration();
        $step = intdiv(now()->getTimestamp(), $seconds);
        $secret = Fortify::currentEncrypter()->decrypt($user->two_factor_secret);

        for ($candidate = $step + $window; $candidate >= $step - $window; $candidate--) {
            if ($engine->verifyKey($secret, $code, 0, $candidate)) {
                return ($candidate + $window + 1) * $seconds;
            }
        }

        return null;
    }

    public function passkeyOptions(Authenticatable $user): array
    {
        abort_unless($user instanceof User, 403);

        return WebAuthn::toBrowserArray(($this->options)($user));
    }

    public function verifiesPasskey(Authenticatable $user, #[\SensitiveParameter] array $assertion, array $options): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        try {
            $credential = WebAuthn::fromJson(json_encode($assertion, JSON_THROW_ON_ERROR), PublicKeyCredential::class);
            $verificationOptions = WebAuthn::fromJson(json_encode($options, JSON_THROW_ON_ERROR), PublicKeyCredentialRequestOptions::class);
            ($this->passkey)($credential, $verificationOptions, $user);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function consumeRecoveryCode(Authenticatable $user, #[\SensitiveParameter] string $code): bool
    {
        return $user instanceof User && app(RedeemRecoveryCodeAction::class)->execute($user, $code);
    }

    /** Upstream local-account sign-in is currently disabled. */
    public function identityProviderUrl(string $issuer, string $redirectUri, array $parameters): string
    {
        abort(403);
    }

    public function identityProviderClaims(string $issuer, string $redirectUri, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier): ?StepUpIdentityData
    {
        return null;
    }

    public function acceptsIdentityAssurance(StepUpActionData $action, StepUpIdentityData $identity): bool
    {
        return false;
    }

    public function audit(Request $request, string $event, ?StepUpMethodEnum $method, ?bool $isBackupEligible = null, ?bool $isBackedUp = null): void
    {
        $subject = $request->user('web');
        $actor = $request->hasSession() && $this->impersonation->isImpersonating($request)
            ? $this->impersonation->actor($request)
            : $subject;
        $activity = activity('auth')->event(ActivityEventEnum::IdentityConfirmation->value)->withProperties([
            'outcome' => $event, 'method' => $method?->value,
            'is_backup_eligible' => $isBackupEligible, 'is_backed_up' => $isBackedUp,
        ]);

        if ($actor instanceof User) {
            $activity->causedBy($actor);
        }

        if ($subject instanceof User) {
            $activity->performedOn($subject);
        }

        $activity->log('Identity confirmation');
    }

    public function notifySessionTerminated(Authenticatable $user): void
    {
        if ($user instanceof User) {
            Log::notice('Identity confirmation terminated a browser session.', ['subject' => $user->subject]);
        }
    }
}
