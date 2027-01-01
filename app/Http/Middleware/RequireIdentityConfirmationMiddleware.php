<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Actions\RevokeOtherBrowserSessionsAction;
use App\Actions\RevokeUserOidcGrantsAction;
use App\Actions\RevokeUserOwnApiKeysAction;
use App\Models\User;
use App\Services\StepUp\FactorRecoveryService;
use App\Services\StepUp\SignaculumStepUpActionService;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Qiick\Access\Contracts\StepUpProductContract;
use Qiick\Access\Data\StepUpConfirmationData;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Access\StepUp\StepUpProtectionService;
use Qiick\Access\StepUp\StepUpService;
use Qiick\ApiKeys\Enums\ApiKeyRevocationReasonEnum;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Protects the execution route and issues a browser challenge only for a permitted action. */
final readonly class RequireIdentityConfirmationMiddleware
{
    private const string PASSKEY_ENROLLMENT = 'identity_confirmation.passkey_enrollment';

    private const string TOTP_ENROLLMENT = 'identity_confirmation.totp_enrollment';

    /** Set while Fortify confirms a pending replacement, so the change is recorded as a replacement. */
    public const string TOTP_REPLACEMENT = 'identity_confirmation.totp_replacement';

    public const array TOTP_SETUP_ROUTES = ['two-factor.qr-code', 'two-factor.secret-key', 'two-factor.confirm'];

    public function __construct(
        private SignaculumStepUpActionService $actions,
        private StepUpProtectionService $protection,
        private StepUpProductContract $product,
        private FactorRecoveryService $recovery,
        private StepUpService $stepUp,
    ) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('web');
        abort_unless($user instanceof User, 403);

        if ($request->routeIs('passkey.store')) {
            return $this->storeConfirmedPasskey($request, $next, $user);
        }

        if ($request->routeIs(...self::TOTP_SETUP_ROUTES)) {
            // Step-up takes its account state lock before the user row lock. Taking it first here lets the
            // confirm code be claimed in the same transaction that makes the new authenticator visible.
            return $this->withLockedCredentialOwner($user, function () use ($request, $next, $user): Response {
                $enrollment = $request->session()->get(self::TOTP_ENROLLMENT);
                $replacement = is_array($enrollment) ? ($enrollment['secret'] ?? null) : null;
                abort_if($user->hasEnabledTwoFactorAuthentication() && ! is_string($replacement), 403);
                $factors = $this->product->factors($request, $user);
                abort_unless($this->product->allowsBrowserSession($request) && $factors->totpGeneration !== null
                    && is_array($enrollment) && ($enrollment['user'] ?? null) === $user->id
                    && ($enrollment['expires'] ?? 0) > now()->getTimestamp()
                    && ($enrollment['credential_version'] ?? null) === $factors->credentialVersion
                    && $factors->hasTotp === is_string($replacement), 423);

                if (is_string($replacement)) {
                    return $this->replaceTotp($request, $next, $user, $replacement);
                }

                $response = $next($request);
                if ($request->routeIs('two-factor.confirm') && $user->refresh()->hasEnabledTwoFactorAuthentication()) {
                    $this->totpConfirmed($request, $user);
                }

                return $response;
            }, lockAccountState: true);
        }

        if (! $this->actions->requiresConfirmation($request, $user)) {
            return $next($request);
        }

        abort_unless($this->product->allowsBrowserSession($request), 403);
        $action = $this->actions->forRequest($request, $user);
        abort_if($action === null, 403);

        if (! $action->needsProof() && $this->protection->hasRecentConfirmation($request)) {
            return $this->runConfirmed($request, $next);
        }

        $execute = function (StepUpConfirmationData $confirmation) use ($request, $next, $user): Response {
            if (! $request->routeIs('passkey.*', 'two-factor.*')) {
                return $this->executeConfirmed($request, $next, $user, $confirmation);
            }

            return $this->withLockedCredentialOwner($user, function () use ($request, $next, $user, $confirmation): Response {
                abort_unless($confirmation->version === $this->product->factors($request, $user)->credentialVersion, 423);

                return $this->executeConfirmed($request, $next, $user, $confirmation);
            });
        };
        if ($this->recovery->isReplacementAction($action)) {
            $recovered = $this->stepUp->consumeFactorRecovery($request, $action, $execute);
            if ($recovered !== null) {
                return $recovered;
            }
        }

        $proof = $request->header('X-Step-Up-Proof');
        if ($action->needsProof() && is_string($proof) && $proof !== '') {
            try {
                return $this->protection->consume($request, $proof, $execute);
            } catch (HttpException $exception) {
                if ($exception->getStatusCode() !== 423) {
                    throw $exception;
                }
            }
        }

        $challenge = [
            'code' => 'identity_confirmation_required',
            'context' => $this->actions->remember($request, $user, $action),
            'purpose' => $action->purpose,
            'typedName' => $action->typedName,
        ];
        if ($this->recovery->isReplacementAction($action)) {
            $recoveryFactors = $this->product->factors($request, $user);
            if ($recoveryFactors->hasRecoveryCode && $this->recovery->policy($request, $action, $recoveryFactors)?->canConfirm === true) {
                $challenge['canUseRecoveryCode'] = true;
            }
        }

        if ($request->isMethod('GET') && in_array('text/html', $request->getAcceptableContentTypes(), true)
            && ! $request->expectsJson() && ! $request->headers->has('X-Inertia')) {
            return Inertia::render('auth/confirm-sensitive-action', [
                'challenge' => $challenge,
            ])->toResponse($request);
        }

        return response()->json($challenge, 423, ['Cache-Control' => 'no-store']);
    }

    /** @param Closure(Request): Response $next */
    private function executeConfirmed(Request $request, Closure $next, User $user, StepUpConfirmationData $confirmation): Response
    {
        $response = $this->runConfirmed($request, $next);
        $expires = $confirmation->verifiedAt + StepUpService::FRESHNESS;
        $isRecovery = $confirmation->method === StepUpMethodEnum::RecoveryCode;

        if ($request->routeIs('passkey.registration-options')) {
            if (! $response->isSuccessful()) {
                return $response;
            }

            $options = $request->session()->get('passkey.registration_options');
            abort_unless(is_string($options), 403);
            $request->session()->put(self::PASSKEY_ENROLLMENT, [
                'user' => $user->id,
                'options' => hash('sha256', $options),
                'credential_version' => $confirmation->version,
                'expires' => $expires,
                'is_recovery' => $isRecovery,
            ]);

            return $response;
        }

        if ($response->isSuccessful() || $response->isRedirection()) {
            if ($isRecovery) {
                $this->revokeAfterRecovery($request, $user);
            } elseif ($request->routeIs('passkey.destroy')) {
                app(RevokeUserOidcGrantsAction::class)->execute($user);
            }
        }

        if ($request->routeIs('two-factor.enable') && ($response->isSuccessful() || $response->isRedirection())) {
            $factors = $this->product->factors($request, $user);
            $request->session()->put(self::TOTP_ENROLLMENT, [
                'user' => $user->id,
                'credential_version' => $factors->credentialVersion,
                'expires' => $expires,
                // EnableTotpAction keeps an active authenticator. Its replacement waits here until its code is verified.
                ...($factors->hasTotp && $request->boolean('force') ? ['secret' => Fortify::currentEncrypter()->encrypt(
                    app(TwoFactorAuthenticationProvider::class)->generateSecretKey(
                        (int) config('fortify-options.two-factor-authentication.secret-length', 16),
                    ),
                )] : []),
            ]);
        }

        return $response;
    }

    /**
     * Serve the pending replacement seed, or switch to it once its code verifies. The active
     * authenticator stays in the database until then.
     *
     * @param  Closure(Request): Response  $next
     */
    private function replaceTotp(Request $request, Closure $next, User $user, string $replacement): Response
    {
        $candidate = (clone $user)->forceFill(['two_factor_secret' => $replacement]);
        if ($request->routeIs('two-factor.qr-code', 'two-factor.secret-key')) {
            return response()->json($request->routeIs('two-factor.qr-code')
                ? ['svg' => $candidate->twoFactorQrCodeSvg(), 'url' => $candidate->twoFactorQrCodeUrl()]
                : ['secretKey' => Fortify::currentEncrypter()->decrypt($replacement)], 200, ['Cache-Control' => 'no-store']);
        }

        // Fortify confirms the user it resolves: verify against the pending seed and save it only on success.
        $request->setUserResolver(static fn (): User => $candidate);
        $request->attributes->set(self::TOTP_REPLACEMENT, true);

        try {
            $response = $next($request);
        } finally {
            $request->setUserResolver(static fn (): User => $user);
        }

        if ($user->refresh()->two_factor_secret === $replacement) {
            // Same revocation as a self-service password change, which keeps only the current browser.
            app(RevokeUserOidcGrantsAction::class)->execute($user);
            app(RevokeOtherBrowserSessionsAction::class)->execute($user, $request->session()->getId());
            $this->totpConfirmed($request, $user);
        }

        return $response;
    }

    /**
     * A recovered account may be in someone else's hands: end what the lost factor protected
     * (qiick/laravel-access recovery guide). Organisation, service and agent keys stay valid.
     */
    private function revokeAfterRecovery(Request $request, User $user): void
    {
        app(RevokeUserOwnApiKeysAction::class)->execute($user, ApiKeyRevocationReasonEnum::Security, $user);
        app(RevokeUserOidcGrantsAction::class)->execute($user);
        app(RevokeOtherBrowserSessionsAction::class)->execute($user, $request->session()->getId());
    }

    /** Forget the pending enrollment and claim its code, so it cannot also be the TOTP half of a step-up. */
    private function totpConfirmed(Request $request, User $user): void
    {
        $request->session()->forget(self::TOTP_ENROLLMENT);
        $this->recovery->restored($request);
        $code = $request->input('code');
        if (is_int($code) || is_string($code)) {
            $code = (string) $code;
            // The account state lock is already held, so the claim commits with the switch.
            $this->stepUp->verifySignInTotp($request, $user, $code);
        }
    }

    /** @param Closure(Request): Response $next */
    private function runConfirmed(Request $request, Closure $next): Response
    {
        $request->attributes->set('signaculum.confirmed_identity', true);

        try {
            return $next($request);
        } finally {
            $request->attributes->remove('signaculum.confirmed_identity');
        }
    }

    /**
     * Passkey creation must answer the exact options issued after confirmation.
     *
     * @param  Closure(Request): Response  $next
     */
    private function storeConfirmedPasskey(Request $request, Closure $next, User $user): Response
    {
        abort_unless($this->product->allowsBrowserSession($request), 403);
        $enrollment = $request->session()->pull(self::PASSKEY_ENROLLMENT);
        $options = $request->session()->get('passkey.registration_options');

        return $this->withLockedCredentialOwner($user, function () use ($request, $next, $user, $enrollment, $options): Response {
            $version = $this->product->factors($request, $user)->credentialVersion;
            abort_unless(is_array($enrollment) && is_string($options)
                && ($enrollment['user'] ?? null) === $user->id
                && ($enrollment['expires'] ?? 0) > now()->getTimestamp()
                && ($enrollment['options'] ?? null) === hash('sha256', $options)
                && ($enrollment['credential_version'] ?? null) === $version, 403);

            $response = $next($request);
            if ($this->product->factors($request, $user)->credentialVersion !== $version) {
                if (($enrollment['is_recovery'] ?? false) === true && ($response->isSuccessful() || $response->isRedirection())) {
                    $this->revokeAfterRecovery($request, $user);
                }
                $this->recovery->restored($request);
            }

            return $response;
        });
    }

    /** @param Closure(): Response $operation */
    private function withLockedCredentialOwner(User $user, Closure $operation, bool $lockAccountState = false): Response
    {
        return $user->getConnection()->transaction(function () use ($user, $operation, $lockAccountState): Response {
            if ($lockAccountState) {
                $this->stepUp->lockAccountState((string) $user->id);
            }

            $live = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless($live->is_active, 403);
            $user->setRawAttributes($live->getAttributes(), true);

            return $operation();
        });
    }
}
