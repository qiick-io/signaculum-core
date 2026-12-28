<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\StepUp\FactorRecoveryService;
use App\Services\StepUp\SignaculumStepUpActionService;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Qiick\Access\Contracts\StepUpProductContract;
use Qiick\Access\Data\StepUpConfirmationData;
use Qiick\Access\StepUp\StepUpProtectionService;
use Qiick\Access\StepUp\StepUpService;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Protects the execution route and issues a browser challenge only for a permitted action. */
final readonly class RequireIdentityConfirmationMiddleware
{
    private const string PASSKEY_ENROLLMENT = 'identity_confirmation.passkey_enrollment';

    private const string TOTP_ENROLLMENT = 'identity_confirmation.totp_enrollment';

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
            return $this->withLockedCredentialOwner($user, function () use ($request, $next, $user): Response {
                abort_if($user->hasEnabledTwoFactorAuthentication(), 403);
                $enrollment = $request->session()->get(self::TOTP_ENROLLMENT);
                $factors = $this->product->factors($request, $user);
                abort_unless($this->product->allowsBrowserSession($request) && $factors->totpGeneration !== null
                    && is_array($enrollment) && ($enrollment['user'] ?? null) === $user->id
                    && ($enrollment['expires'] ?? 0) > now()->getTimestamp()
                    && ($enrollment['credential_version'] ?? null) === $factors->credentialVersion, 423);

                $response = $next($request);
                if ($request->routeIs('two-factor.confirm') && $user->refresh()->hasEnabledTwoFactorAuthentication()) {
                    $this->recovery->restored($request);
                }

                return $response;
            });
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

        if ($request->routeIs('passkey.registration-options') && $response->isSuccessful()) {
            $options = $request->session()->get('passkey.registration_options');
            abort_unless(is_string($options), 403);
            $request->session()->put(self::PASSKEY_ENROLLMENT, [
                'user' => $user->id,
                'options' => hash('sha256', $options),
                'credential_version' => $confirmation->version,
                'expires' => $expires,
            ]);
        }

        if ($request->routeIs('two-factor.enable') && ($response->isSuccessful() || $response->isRedirection())) {
            $request->session()->put(self::TOTP_ENROLLMENT, [
                'user' => $user->id,
                'credential_version' => $this->product->factors($request, $user)->credentialVersion,
                'expires' => $expires,
            ]);
        }

        return $response;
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
                $this->recovery->restored($request);
            }

            return $response;
        });
    }

    /** @param Closure(): Response $operation */
    private function withLockedCredentialOwner(User $user, Closure $operation): Response
    {
        return $user->getConnection()->transaction(function () use ($user, $operation): Response {
            $live = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless($live->is_active, 403);
            $user->setRawAttributes($live->getAttributes(), true);

            return $operation();
        });
    }
}
