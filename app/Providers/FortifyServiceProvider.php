<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\DisableTotpAction;
use App\Actions\Fortify\EnableTotpAction;
use App\Actions\Fortify\ResetUserPassword;
use App\Http\Controllers\Settings\RecoveryCodesController;
use App\Http\Requests\Auth\ValidateSetupLinkRequest;
use App\Http\Responses\LogoutResponse;
use App\Models\User;
use App\Services\AuthenticationContextService;
use App\Services\LdapBindAuthenticationService;
use App\Services\LoginLockoutService;
use App\Services\OidcReauthenticationService;
use App\Services\SettingsRepositoryService;
use App\Services\SetupTokenService;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\PasswordBroker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\RecoveryCodeController;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Http\Requests\PasskeyVerificationRequest;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;
use Qiick\Access\Passwords\PasswordSignInTimeboxService;
use Qiick\Oidc\Services\SsoOnlyModeService;
use RuntimeException;
use Webauthn\AuthenticatorAssertionResponse;

/**
 * Fortify views, actions and rate limiters. Public self-registration is off: users join through
 * organisation invitations (or the first-owner setup wizard).
 */
class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(LogoutResponseContract::class, LogoutResponse::class);
        // The broker may issue and redeem a reset token only for a verified current address.
        Auth::provider('verified-email', static fn ($app, array $config): EloquentUserProvider => (
            new EloquentUserProvider($app['hash'], $config['model'])
        )->withQuery(static fn ($query) => $query->useWritePdo()->whereNotNull('email_verified_at')));

        // An unknown email, or one that asked a moment ago, gets the answer of a sent link, so the
        // form does not reveal who has an account.
        $this->app->bind(FailedPasswordResetLinkRequestResponse::class, fn (): SuccessfulPasswordResetLinkRequestResponse => $this->app->make(
            SuccessfulPasswordResetLinkRequestResponse::class, ['status' => PasswordBroker::RESET_LINK_SENT],
        ));
        $this->app->bind(DisableTwoFactorAuthentication::class, DisableTotpAction::class);
        $this->app->bind(EnableTwoFactorAuthentication::class, EnableTotpAction::class);
        $this->app->bind(RecoveryCodeController::class, RecoveryCodesController::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureAuthentication();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);
    }

    /**
     * Refuse inactive users on every local login path (password, two-factor and passkey).
     *
     * LDAP-sourced users authenticate only by binding to the directory (#187); the local
     * password hash is never consulted for them. Directory unreachable fails closed with a
     * distinct message so local and break-glass admins keep working. Passkey *login*
     * (guest / first factor) is refused for LDAP users; `passkey.confirm` stays available
     * as a second factor after a successful bind. Password confirmation also binds.
     */
    private function configureAuthentication(): void
    {
        $authenticate = function (Request $request): ?User {
            // A new password attempt supersedes any challenge staged by email sign-in.
            app(AuthenticationContextService::class)->reset();
            $request->session()->forget(['login.id', 'login.remember']);

            $loginLockoutService = app(LoginLockoutService::class);
            $user = User::query()->where('email', $request->input(Fortify::username()))->first();

            if ($user === null) {
                return null;
            }

            if ($loginLockoutService->isLocked($user)) {
                throw ValidationException::withMessages([
                    Fortify::username() => __('This account is temporarily locked. Try again later or ask an administrator to unlock it.'),
                ]);
            }

            if (! $user->is_active) {
                return null;
            }

            $canUseLocalLogin = app(SsoOnlyModeService::class)->canUseLocalLogin($user);

            if ($user->isLdapSourced()) {
                try {
                    $isBound = app(LdapBindAuthenticationService::class)
                        ->attempt($user, (string) $request->input('password'));
                } catch (RuntimeException) {
                    throw ValidationException::withMessages([
                        Fortify::username() => __('The identity directory is unreachable. Sign in with a local account or try again later.'),
                    ]);
                }

                // In SSO-only mode a correct password gets the answer, the lockout count and the time of
                // a wrong one, so nobody can test leaked passwords here.
                if (! $isBound || ! $canUseLocalLogin) {
                    $loginLockoutService->recordFailure($user);

                    return null;
                }

                $loginLockoutService->clear($user);

                return $user;
            }

            $password = (string) $request->input('password');

            if ($user->password === null || ! Hash::check($password, $user->password) || ! $canUseLocalLogin) {
                $loginLockoutService->recordFailure($user);

                return null;
            }

            // This authenticator replaces the session guard's attempt(), and with it Laravel's
            // rehash on login: a legacy bcrypt hash moves to Argon2id here (qiick/laravel-access).
            if (config()->boolean('hashing.rehash_on_login', true) && Hash::needsRehash($user->password)) {
                $rehash = Hash::make($password);
                // Only over the hash just verified, on a still active account: a password reset
                // or change committed meanwhile wins, and this sign-in with the old one stops.
                $isRehashed = User::query()->whereKey($user->getKey())
                    ->where('password', $user->password)
                    ->where('is_active', true)
                    ->update(['password' => $rehash]) === 1;

                if (! $isRehashed) {
                    return null;
                }

                $user->setRawAttributes(['password' => $rehash] + $user->getAttributes(), true);
            }

            $loginLockoutService->clear($user);

            return $user;
        };

        // A rejected sign-in always takes the same minimum time, so it does not reveal whether
        // the account exists (qiick/laravel-access).
        Fortify::authenticateUsing(fn (Request $request): ?User => app(PasswordSignInTimeboxService::class)
            ->authenticate(fn (): ?User => $authenticate($request)));

        Fortify::confirmPasswordsUsing(function (mixed $user, ?string $password): bool {
            if (! $user instanceof User) {
                return false;
            }

            if ($user->isLdapSourced()) {
                try {
                    return app(LdapBindAuthenticationService::class)->attempt($user, (string) $password);
                } catch (RuntimeException) {
                    return false;
                }
            }

            return $user->password !== null
                && Hash::check((string) $password, $user->password);
        });

        // passkey.login is guest-only (first factor). LDAP users must bind first;
        // passkey.confirm (auth middleware) remains available as a second factor.
        Passkeys::authorizeLoginUsing(function (Request $request, PasskeyUser $user, Passkey $passkey): bool {
            if (! $user instanceof User || ! $user->is_active || $user->isLdapSourced()) {
                return false;
            }

            // Laravel calls this hook only after verifying the assertion's signature.
            // The verification flag must come from this assertion rather than enrollment.
            $assertion = $request instanceof PasskeyVerificationRequest ? $request->credential()->response : null;
            $authenticationContext = app(AuthenticationContextService::class);
            $authenticationContext->reset();
            $authenticationContext->recordPasskey(
                $passkey,
                $user->getKey(),
                $assertion instanceof AuthenticatorAssertionResponse && $assertion->authenticatorData->isUserVerified(),
            );

            return true;
        });
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(function (Request $request) {
            $settings = app(SettingsRepositoryService::class);

            return Inertia::render('auth/login', [
                'canResetPassword' => Features::enabled(Features::resetPasswords()),
                'canEmailCodeLogin' => $settings->isEmailCodeLoginEnabled()
                    && ! app(OidcReauthenticationService::class)->isOrganisationMfaRequired(),
                'status' => $request->session()->get('status'),
            ]);
        });

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/verify-email', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/confirm-password'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('first-run-setup', function (Request $request): Limit {
            $hasValidLink = app(SetupTokenService::class)->isValid(ValidateSetupLinkRequest::tokenFromBody($request));

            // Only a verified link gets its own bucket. Guesses share the resolved client IP.
            return Limit::perMinute(10)->by($hasValidLink ? 'valid-link' : 'ip:'.$request->ip());
        });

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(app(SettingsRepositoryService::class)->loginMaxAttempts())->by($throttleKey);
        });

        RateLimiter::for('passkeys', function (Request $request) {
            return Limit::perMinute(10)->by(
                ($request->input('credential.id') ?: $request->session()->getId()).'|'.$request->ip(),
            );
        });

        RateLimiter::for('password-reset', function (Request $request) {
            return Limit::perMinute((int) config('oidc.rate_limits.password_reset_per_minute', 5))
                ->by((string) $request->ip());
        });
    }
}
