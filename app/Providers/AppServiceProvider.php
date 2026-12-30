<?php

declare(strict_types=1);

namespace App\Providers;

use App\Console\QueueResumeCommand;
use App\Console\ResilientQueueWorkCommand;
use App\Enums\EmailTemplateTypeEnum;
use App\Enums\OidcScopeEnum;
use App\Enums\WebhookEventEnum;
use App\Http\Controllers\Oidc\AuthorizationEndpointPostController;
use App\Http\Controllers\Oidc\ResourceAuthorizationController;
use App\Http\Middleware\AddIssuerToAuthorizationResponseMiddleware;
use App\Http\Middleware\ConsumeOidcConsentMiddleware;
use App\Http\Middleware\EnforceMaximumAuthenticationAgeMiddleware;
use App\Http\Middleware\PreservePasswordConfirmationMiddleware;
use App\Http\Middleware\RejectUnsupportedRequestObjectMiddleware;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Http\Middleware\ResolvePushedAuthorizationRequestMiddleware;
use App\Models\ApiKey;
use App\Models\Client;
use App\Models\User;
use App\Models\UserGroup;
use App\Oidc\IdTokenResponse;
use App\Oidc\OidcAccessToken;
use App\Oidc\OidcAccessTokenValidator;
use App\Oidc\OidcAuthCodeGrant;
use App\Oidc\OidcAuthCodeRepository;
use App\Oidc\OidcClientCredentialsGrant;
use App\Oidc\OidcDeviceCodeGrant;
use App\Oidc\OidcDeviceCodeRepository;
use App\Oidc\OidcRefreshTokenGrant;
use App\Oidc\OidcRefreshTokenRepository;
use App\Policies\ActivityPolicy;
use App\Policies\ApplicationPolicy;
use App\Policies\DynamicClientRegistrationPolicy;
use App\Policies\SettingPolicy;
use App\Services\Access\AccessActiveUsersService;
use App\Services\Access\AccessAuthorizationResponderService;
use App\Services\Access\AccessRoleCatalogService;
use App\Services\Access\AccessTwoFactorPolicyService;
use App\Services\Access\AccessTwoFactorResponderService;
use App\Services\Access\OrganisationPerimeterService;
use App\Services\Access\ResourceAccessGovernanceService;
use App\Services\AccessTokenKeyService;
use App\Services\ActiveTokenUserService;
use App\Services\ActivityActorService;
use App\Services\ActivityAnonymiserService;
use App\Services\ActivityOrganisationResolverService;
use App\Services\ActivityRetentionService;
use App\Services\ApiKeyAuthorizerService;
use App\Services\ApiKeyErasureRepositoryService;
use App\Services\ApiKeyExpiryRecipientService;
use App\Services\ApiKeyLifetimeService;
use App\Services\ApiKeyRepositoryService;
use App\Services\ApiKeyScopeVocabularyService;
use App\Services\EmailTemplateService;
use App\Services\InstanceAdminDemotionService;
use App\Services\InstanceSettingsSchemaService;
use App\Services\PendingAuthorizationService;
use App\Services\ResourceIndicatorService;
use App\Services\SettingsActorService;
use App\Services\SettingsRepositoryService;
use App\Services\SignInIdentifierService;
use App\Services\StepUp\FactorRecoveryService;
use App\Services\StepUp\SignaculumStepUpActionService;
use App\Services\StepUp\SignaculumStepUpService;
use App\Services\TokenFamilyService;
use App\Services\UpstreamOidcSettingsService;
use App\Services\WebhookDispatcherService;
use App\Services\WebhookEndpointNoticeRecipientsService;
use Carbon\CarbonImmutable;
use DateInterval;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Queue\Console\ResumeCommand;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Queue\Worker;
use Illuminate\Routing\Route as MatchedRoute;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Passport\Bridge\AccessTokenRepository;
use Laravel\Passport\Bridge\AuthCodeRepository;
use Laravel\Passport\Bridge\DeviceCodeRepository;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\Http\Controllers\AuthorizationController as PassportAuthorizationController;
use Laravel\Passport\Passport;
use Laravel\Passport\Scope;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\ResourceServer;
use Qiick\Access\Contracts\ActiveUsersContract;
use Qiick\Access\Contracts\ActorResolverContract;
use Qiick\Access\Contracts\AuthorizationResponderContract;
use Qiick\Access\Contracts\PerimeterActorResolverContract;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Contracts\ResourceGrantGovernanceContract;
use Qiick\Access\Contracts\ResourceRoleDelegationContract;
use Qiick\Access\Contracts\RoleCatalogContract;
use Qiick\Access\Contracts\StepUpProductContract;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Contracts\TwoFactorPolicyContract;
use Qiick\Access\Contracts\TwoFactorResponderContract;
use Qiick\Access\Laravel\ContainerActorResolver;
use Qiick\Access\Laravel\SpatieTeamContext;
use Qiick\Access\Principals\UserDeletionProtectionService;
use Qiick\Access\Resources\ResourceRegistryService;
use Qiick\ApiKeys\ApiKeyAuthenticationService;
use Qiick\ApiKeys\ApiKeyUsageService;
use Qiick\ApiKeys\Contracts\ApiKeyErasureRepositoryContract;
use Qiick\ApiKeys\Contracts\ApiKeyRepositoryContract;
use Qiick\ApiKeys\Contracts\AttemptLimiterContract;
use Qiick\ApiKeys\Contracts\ClockContract;
use Qiick\ApiKeys\Contracts\ExpiryRecipientResolverContract;
use Qiick\ApiKeys\Contracts\KeyAuthorizerContract;
use Qiick\ApiKeys\Contracts\LifetimePolicyContract;
use Qiick\ApiKeys\Contracts\ScopeVocabularyContract;
use Qiick\ApiKeys\FailedAttemptLimiterService;
use Qiick\ApiKeys\IpAllowlistService;
use Qiick\ApiKeys\TokenCodecService;
use Qiick\Audit\Contracts\AuditActorResolverContract;
use Qiick\Audit\Contracts\AuditAnonymiserContract;
use Qiick\Audit\Models\Activity as ActivityModel;
use Qiick\HttpBasics\Http\ThrottleRequestsWithRateLimitHeadersMiddleware;
use Qiick\Oidc\Contracts\SsoSettingsContract;
use Qiick\Outbound\Contracts\WebhookEndpointNoticeRecipientsContract;
use Qiick\Settings\Contracts\SettingsActorResolverContract;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use RuntimeException;
use Spatie\Activitylog\Facades\Activity;
use Symfony\Component\HttpFoundation\Response;

/**
 * Boots Signaculum application defaults: Passport OIDC wiring, rate limits,
 * activity logging, transactional mail templates, and shared auth listeners.
 */
class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->extend(ResumeCommand::class, fn (): ResumeCommand => new QueueResumeCommand);
        $this->app->extend(WorkCommand::class, fn (): WorkCommand => new ResilientQueueWorkCommand(
            $this->app->make('queue.worker'), $this->app->make('cache.store'),
        ));

        // Device authorization (RFC 8628) is enabled; Passport registers the grant and routes.
        Passport::$deviceCodeGrantEnabled = true;

        $this->app->bind(PassportAuthorizationController::class, ResourceAuthorizationController::class);
        $this->app->when(ResourceAuthorizationController::class)->needs(StatefulGuard::class)
            ->give(fn () => Auth::guard(config('passport.guard')));
        $this->app->bind(AuthCodeRepository::class, OidcAuthCodeRepository::class);
        $this->app->bind(DeviceCodeRepository::class, OidcDeviceCodeRepository::class);
        $this->app->bind(RefreshTokenRepository::class, OidcRefreshTokenRepository::class);
        $this->app->scoped(SettingsRepositoryService::class);
        $this->app->tag(InstanceSettingsSchemaService::class, [SettingsSchemaContract::class]);
        $this->app->bind(SettingsActorResolverContract::class, SettingsActorService::class);
        $this->app->bind(SsoSettingsContract::class, UpstreamOidcSettingsService::class);
        $this->app->bind(AuditActorResolverContract::class, ActivityActorService::class);
        $this->app->bind(AuditAnonymiserContract::class, ActivityAnonymiserService::class);
        // One instance per process, so a tracked change nested in another is reported once.
        $this->app->singleton(InstanceAdminDemotionService::class);
        $this->app->bind(WebhookEndpointNoticeRecipientsContract::class, WebhookEndpointNoticeRecipientsService::class);

        $this->registerApiKeys();
        $this->registerAccess();
    }

    /**
     * Admin API keys run on qiick/laravel-api-keys: the product binds its table, its rules and
     * its scope vocabulary, and builds the authenticator from `config/api-keys.php`.
     */
    protected function registerApiKeys(): void
    {
        $this->app->singleton(ApiKeyRepositoryContract::class, ApiKeyRepositoryService::class);
        // Only ErasureOrchestratorService resolves it (ApiKeysEraser), never the request path.
        $this->app->bind(ApiKeyErasureRepositoryContract::class, ApiKeyErasureRepositoryService::class);
        // These services use the request's perimeter, which expires between worker requests and jobs.
        $this->app->scoped(KeyAuthorizerContract::class, ApiKeyAuthorizerService::class);
        $this->app->singleton(ScopeVocabularyContract::class, ApiKeyScopeVocabularyService::class);
        $this->app->scoped(ExpiryRecipientResolverContract::class, ApiKeyExpiryRecipientService::class);
        // The fleet lifetime ceiling, which configuration may lower.
        $this->app->singleton(LifetimePolicyContract::class, ApiKeyLifetimeService::class);

        $this->app->scoped(ApiKeyAuthenticationService::class, fn ($app): ApiKeyAuthenticationService => new ApiKeyAuthenticationService(
            codec: $app->make(TokenCodecService::class),
            repository: $app->make(ApiKeyRepositoryContract::class),
            authorizer: $app->make(KeyAuthorizerContract::class),
            vocabulary: $app->make(ScopeVocabularyContract::class),
            ipAllowlist: $app->make(IpAllowlistService::class),
            usageRecorder: $app->make(ApiKeyUsageService::class),
            clock: $app->make(ClockContract::class),
            attemptLimiter: $app->make(AttemptLimiterContract::class),
            failedAttemptLimiter: app(FailedAttemptLimiterService::class),
            usageThrottleSeconds: config()->integer('api-keys.usage_throttle_seconds'),
            bypassThrottleOnIpChange: config()->boolean('api-keys.usage_bypass_throttle_on_ip_change'),
            defaultRateLimitPerMinute: config()->integer('api-keys.default_rate_limit_per_minute'),
        ));
    }

    /**
     * Roles, groups, principals and the super-admin `Gate::before` run on qiick/laravel-access,
     * which registers the one `Gate::before` itself and flushes its resolver on Spatie's role
     * and permission events: super-admin passes permission-name abilities for web sessions only,
     * never for API actors, and model policies decide for themselves (they keep invariants that
     * bind super-admins too). The product binds its role names, its two-factor rule and its
     * refusals; boot fails without them (AC12).
     */
    protected function registerAccess(): void
    {
        $this->app->scoped(
            StepUpProductContract::class,
            SignaculumStepUpService::class,
        );
        $this->app->singleton(ActorResolverContract::class, ContainerActorResolver::class);
        $this->app->singleton(TeamContextContract::class, SpatieTeamContext::class);
        $this->app->singleton(ResourceRegistryService::class, OrganisationPerimeterService::registry(...));
        $this->app->scoped(OrganisationPerimeterService::class);
        $this->app->alias(OrganisationPerimeterService::class, PerimeterActorResolverContract::class);
        $this->app->scoped(ResourceAccessGovernanceService::class);
        $this->app->alias(ResourceAccessGovernanceService::class, ResourceGrantGovernanceContract::class);
        $this->app->alias(ResourceAccessGovernanceService::class, ResourceRoleDelegationContract::class);
        $this->app->singleton(RoleCatalogContract::class, AccessRoleCatalogService::class);
        $this->app->singleton(TwoFactorPolicyContract::class, AccessTwoFactorPolicyService::class);
        $this->app->singleton(TwoFactorResponderContract::class, AccessTwoFactorResponderService::class);
        $this->app->singleton(AuthorizationResponderContract::class, AccessAuthorizationResponderService::class);
        $this->app->singleton(ActiveUsersContract::class, AccessActiveUsersService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Pause polling costs two cache reads per worker loop on the database store. Off for every
        // process, so queue:pause and queue:resume refuse instead of claiming a pause no worker reads.
        Worker::$pausable = false;

        // Eloquent and vendor writers use PHP's default zone for offset-free DATETIME
        // values. Apply display time zones only when formatting for a person.
        date_default_timezone_set('UTC');

        // Fail closed if the configured API key lifetime is outside the fleet range.
        app(ApiKeyLifetimeService::class)->maximumLifetimeDays();

        // Inertia keeps shared props on a singleton: a long-lived worker would show one visitor's props to the next.
        Event::listen(RequestHandled::class, static fn () => Inertia::flushShared());
        UserDeletionProtectionService::register();
        Gate::define(SettingPolicy::UPDATE_ABILITY, [SettingPolicy::class, 'update']);
        Event::listen(CommandStarting::class, static function (CommandStarting $event): void {
            if ($event->command === 'oidc:configure' && $event->input->hasParameterOption('--write-env')) {
                throw new \InvalidArgumentException('OIDC_ISSUER is reserved for the Signaculum provider. Run oidc:configure without --write-env.');
            }

            // A purge run by hand deletes activity with the policy of Settings → General too.
            if (in_array($event->command, ActivityRetentionService::PURGE_COMMANDS, true)) {
                app(ActivityRetentionService::class)->applyPolicy();
            }
        });
        $this->configureDefaults();
        $this->configureTrustedProxies();
        $this->configureTransactionalEmailTemplates();
        $this->configureRateLimiting();
        $this->configureOpenIdConnect();
        $this->configureActivityLogging();
        $this->configureApiKeyGuard();
        $this->bindManagedUser();
        $this->attachIdentityConfirmation();
        $this->registerAuthActivityListeners();
        $this->attachOidcRateLimitMiddleware();
        $this->attachAuthorizationResponseIssuerMiddleware();
        // Order matters: a PAR request_uri is expanded before max_age / prompt=login run.
        $this->attachUnsupportedRequestObjectMiddleware();
        $this->attachPushedAuthorizationRequestMiddleware();
        $this->attachMaximumAuthenticationAgeMiddleware();
        $this->configureAuthorizationEndpointPost();
    }

    /** Package and product routes share the same confirmation policy. */
    private function attachIdentityConfirmation(): void
    {
        $this->app->booted(function (): void {
            $protected = [
                ...SignaculumStepUpActionService::RECENT,
                ...SignaculumStepUpActionService::PROOF,
                ...RequireIdentityConfirmationMiddleware::TOTP_SETUP_ROUTES,
                'passkey.store',
            ];

            foreach (Route::getRoutes()->getRoutes() as $route) {
                if (in_array($route->getName(), $protected, true)) {
                    $route->middleware(RequireIdentityConfirmationMiddleware::class);
                    $route->withoutMiddleware('password.confirm');
                }

                if (in_array($route->getName(), ['access.step-up.verify', 'access.step-up.callback'], true)) {
                    $route->middleware(PreservePasswordConfirmationMiddleware::class);
                }

                if ($route->named('access.step-up.*')) {
                    $route->middleware('auth');
                }
            }
        });
    }

    /**
     * Verification and password-reset mail use instance-admin templates (#53), with
     * Signaculum-branded locale defaults when no override is saved.
     */
    protected function configureTransactionalEmailTemplates(): void
    {
        VerifyEmail::toMailUsing(function (object $notifiable, string $url): MailMessage {
            return $this->transactionalMail(
                EmailTemplateTypeEnum::Verification,
                $notifiable,
                [
                    'url' => $url,
                ],
            );
        });

        ResetPassword::toMailUsing(function (object $notifiable, string $token): MailMessage {
            $email = method_exists($notifiable, 'getEmailForPasswordReset')
                ? $notifiable->getEmailForPasswordReset()
                : (string) data_get($notifiable, 'email', '');

            $url = url(route('password.reset', [
                'token' => $token,
                'email' => $email,
            ], false));

            $expireMinutes = (int) config(
                'auth.passwords.'.config('auth.defaults.passwords').'.expire',
                60,
            );

            return $this->transactionalMail(
                EmailTemplateTypeEnum::Reset,
                $notifiable,
                [
                    'url' => $url,
                    'expire_minutes' => $expireMinutes,
                ],
            );
        });
    }

    /**
     * @param  array<string, string|int>  $extraPlaceholders
     */
    private function transactionalMail(
        EmailTemplateTypeEnum $type,
        object $notifiable,
        array $extraPlaceholders,
    ): MailMessage {
        $settings = app(SettingsRepositoryService::class);
        $locale = $notifiable instanceof User && is_string($notifiable->locale) && $notifiable->locale !== ''
            ? $notifiable->locale
            : $settings->defaultLanguage();

        $userName = $notifiable instanceof User
            ? $notifiable->name
            : (string) data_get($notifiable, 'name', '');

        return app(EmailTemplateService::class)->mailMessage(
            $type,
            $locale,
            [
                'app_name' => $settings->appName(),
                'user_name' => $userName,
                ...$extraPlaceholders,
            ],
        );
    }

    /**
     * Named limiters for OIDC and invite endpoints (S6). Limits read config at
     * request time so tests can lower them without re-registering.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('oidc-token', function (Request $request) {
            return Limit::perMinute((int) config('oidc.rate_limits.token_per_minute', 60))
                ->by((string) $request->ip());
        });

        RateLimiter::for('oidc-registration', fn (Request $request): Limit => Limit::perMinute(DynamicClientRegistrationPolicy::ATTEMPTS_PER_MINUTE)
            ->by((string) $request->ip()));

        RateLimiter::for('oidc-authorize', function (Request $request) {
            return Limit::perMinute((int) config('oidc.rate_limits.authorize_per_minute', 60))
                ->by((string) $request->ip());
        });

        RateLimiter::for('oidc-end-session', function (Request $request) {
            return Limit::perMinute((int) config('oidc.rate_limits.end_session_per_minute', 30))
                ->by((string) $request->ip());
        });

        RateLimiter::for('oidc-introspect', function (Request $request) {
            return Limit::perMinute((int) config('oidc.rate_limits.introspect_per_minute', 60))
                ->by((string) $request->ip());
        });

        // RFC 8628 §5.1: slow user-code guessing. A user code carries about 34.6 bits
        // (8 of 20 letters), safe only while guesses are throttled. Codes are checked on a
        // signed-in route, so the budget is per account as well as per IP: spreading
        // guesses over many addresses does not buy one account more attempts.
        RateLimiter::for('oidc-device', function (Request $request) {
            $perMinute = (int) config('oidc.rate_limits.device_per_minute', 60);
            $limits = [Limit::perMinute($perMinute)->by('ip:'.$request->ip())];
            $userIdentifier = $request->user()?->getAuthIdentifier();

            if ($userIdentifier !== null) {
                $limits[] = Limit::perMinute($perMinute)->by('user:'.$userIdentifier);
            }

            return $limits;
        });

        // Reserved for organisation invitation POSTs (S5); registered now so routes can attach it.
        RateLimiter::for('organisation-invitations', function (Request $request) {
            $identifier = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return Limit::perMinute((int) config('oidc.rate_limits.organisation_invitations_per_minute', 10))
                ->by((string) $identifier);
        });

        // Any verified user may create organisations (OrganisationPolicy::create), so a cap per
        // user keeps one account from filling the table or squatting slugs in bulk.
        RateLimiter::for('organisation-creations', function (Request $request) {
            $identifier = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return Limit::perHour((int) config('oidc.rate_limits.organisation_creations_per_hour', 10))
                ->by((string) $identifier);
        });

        RateLimiter::for('account-export', function (Request $request) {
            $identifier = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return Limit::perMinute(6)->by((string) $identifier);
        });

        RateLimiter::for('email-login-code', function (Request $request) {
            $email = strtolower((string) $request->input('email', ''));

            $addressLimit = Limit::perMinute(5)->by('address:'.$email.'|'.$request->ip());

            return $request->routeIs('login.email-code.store')
                ? [Limit::perMinute(5)->by('account:'.$email), $addressLimit]
                : [$addressLimit];
        });
    }

    /**
     * Passport registers `/oauth/authorize` and `/oauth/token` itself; append the
     * named throttle middleware once the route collection is ready.
     */
    protected function attachOidcRateLimitMiddleware(): void
    {
        $this->app->booted(function (): void {
            $authorizeRouteNames = [
                'passport.authorizations.authorize',
                'passport.authorizations.approve',
                'passport.authorizations.deny',
            ];

            $deviceRouteNames = [
                'passport.device',
                'passport.device.code',
                'passport.device.authorizations.authorize',
                'passport.device.authorizations.approve',
                'passport.device.authorizations.deny',
            ];

            foreach (Route::getRoutes()->getRoutes() as $route) {
                $routeName = $route->getName();

                // Machine endpoint: the IETF RateLimit fields tell clients how to pace token requests.
                if ($routeName === 'passport.token') {
                    $route->middleware(ThrottleRequestsWithRateLimitHeadersMiddleware::using('oidc-token'));
                }

                if (is_string($routeName) && in_array($routeName, $authorizeRouteNames, true)) {
                    $route->middleware('throttle:oidc-authorize');
                }

                if (is_string($routeName) && in_array($routeName, $deviceRouteNames, true)) {
                    $route->middleware('throttle:oidc-device');
                }

                if ($routeName === 'password.email') {
                    $route->middleware('throttle:password-reset');
                }
            }
        });
    }

    /**
     * RFC 9207 `iss` only on Passport authorization responses (authorize / approve / deny).
     *
     * Must not run on the whole `web` group: an unrelated redirect whose query already
     * has `code` or `error` must stay untouched.
     */
    protected function attachAuthorizationResponseIssuerMiddleware(): void
    {
        $this->app->booted(function (): void {
            $authorizeRouteNames = [
                'passport.authorizations.authorize',
                'passport.authorizations.approve',
                'passport.authorizations.deny',
            ];

            foreach (Route::getRoutes()->getRoutes() as $route) {
                $routeName = $route->getName();

                if (is_string($routeName) && in_array($routeName, $authorizeRouteNames, true)) {
                    $route->middleware(AddIssuerToAuthorizationResponseMiddleware::class);
                }
            }
        });
    }

    /**
     * OIDC Core §3.1.2.1 `max_age` / `prompt=login` on authorize GET and form POST.
     *
     * Must run before Passport's AuthorizationController so re-authentication does not
     * rely on Passport's own logout (which would fan out back-channel logout).
     */
    protected function attachMaximumAuthenticationAgeMiddleware(): void
    {
        $this->app->booted(function (): void {
            foreach (Route::getRoutes()->getRoutes() as $route) {
                $routeName = $route->getName();

                if (in_array($routeName, [
                    'passport.authorizations.authorize',
                    'passport.authorizations.approve',
                ], true)) {
                    $route->middleware(EnforceMaximumAuthenticationAgeMiddleware::class);
                }
            }
        });
    }

    /**
     * OIDC Core §6.1 / §3.1.2.6: reject `request` / `request_uri` when unsupported.
     *
     * Must run before Passport validates the authorization request so a Request Object
     * never produces a code that ignored `state` / `nonce` from the JWT. Also on the
     * approve route name: form POST authorization requests share that path.
     */
    protected function attachUnsupportedRequestObjectMiddleware(): void
    {
        $this->app->booted(function (): void {
            foreach (Route::getRoutes()->getRoutes() as $route) {
                $routeName = $route->getName();

                if (in_array($routeName, [
                    'passport.authorizations.authorize',
                    'passport.authorizations.approve',
                ], true)) {
                    $route->middleware(RejectUnsupportedRequestObjectMiddleware::class);
                }
            }
        });
    }

    /**
     * RFC 9126 §4 / §6: expand PAR `request_uri` on the authorization endpoint and
     * refuse plain requests from clients that require PAR.
     *
     * {@see RejectUnsupportedRequestObjectMiddleware} lets PAR URIs through; this
     * middleware consumes them (or returns `invalid_request`) before Passport runs.
     */
    protected function attachPushedAuthorizationRequestMiddleware(): void
    {
        $this->app->booted(function (): void {
            foreach (Route::getRoutes()->getRoutes() as $route) {
                $routeName = $route->getName();

                if (in_array($routeName, [
                    'passport.authorizations.authorize',
                    'passport.authorizations.approve',
                ], true)) {
                    $route->middleware(ResolvePushedAuthorizationRequestMiddleware::class);
                }
            }
        });
    }

    /**
     * OIDC Core §3.1.2.1: accept form-serialized POST authorization requests.
     *
     * Passport maps POST `/oauth/authorize` to consent approval only (and wraps it in
     * `auth`). Replace the action with {@see AuthorizationEndpointPostController} and
     * drop the route-level `auth` middleware so guests can POST an authorization
     * request and be sent to login, matching GET. Consent still requires a session.
     */
    protected function configureAuthorizationEndpointPost(): void
    {
        $this->app->booted(function (): void {
            foreach (Route::getRoutes()->getRoutes() as $route) {
                if (in_array($route->getName(), ['passport.authorizations.approve', 'passport.authorizations.deny'], true)) {
                    $route->middleware(ConsumeOidcConsentMiddleware::class);
                }

                if ($route->getName() !== 'passport.authorizations.approve') {
                    continue;
                }

                $route->action['uses'] = AuthorizationEndpointPostController::class.'@__invoke';
                $route->action['controller'] = AuthorizationEndpointPostController::class.'@__invoke';

                $middleware = $route->action['middleware'] ?? [];

                if (! is_array($middleware)) {
                    continue;
                }

                $route->action['middleware'] = array_values(array_filter(
                    $middleware,
                    function (mixed $name): bool {
                        if (! is_string($name)) {
                            return true;
                        }

                        return $name !== 'auth' && ! str_starts_with($name, 'auth:');
                    },
                ));
            }
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        // Lazy loading, silently discarded and missing attributes throw outside
        // production, so tests catch them (qiick standards, Automated checks).
        Model::shouldBeStrict(! app()->isProduction());

        // Settings → Authentication & security: the shared qiick/laravel-access rule for the saved
        // policy and breach check. It replaces the package's registration, which reads config.
        Password::defaults(fn (): Password => app(SettingsRepositoryService::class)->passwordRule());
    }

    /**
     * Honour TRUSTED_PROXIES / APP_URL behind a TLS-terminating proxy.
     *
     * `php artisan serve` only passes a short env whitelist into the PHP built-in
     * server worker, so bootstrap/app.php getenv('TRUSTED_PROXIES') is often empty
     * there. Config is loaded from `.env` after Dotenv, so this boot hook is the
     * reliable place for local Docker conformance and CI `artisan serve`. An
     * empty override leaves Laravel Cloud's managed proxy detection in effect.
     *
     * @throws RuntimeException at boot when the list holds a catch-all entry
     */
    protected function configureTrustedProxies(): void
    {
        $appUrl = (string) config('app.url');

        if (str_starts_with($appUrl, 'https://')) {
            URL::forceScheme('https');
        }

        $configuredProxies = config('app.trusted_proxies');
        $trustedProxies = is_string($configuredProxies) ? trim($configuredProxies) : '';

        if ($trustedProxies === '') {
            return;
        }

        $proxies = array_values(array_filter(array_map(trim(...), explode(',', $trustedProxies))));

        // A catch-all lets any client that reaches the app port forge its IP, scheme and host.
        foreach ($proxies as $proxy) {
            if (in_array($proxy, ['*', '**'], true) || str_ends_with($proxy, '/0')) {
                throw new RuntimeException("TRUSTED_PROXIES must list the reverse proxy addresses or CIDRs as the app sees them. Remove the catch-all entry \"{$proxy}\". On Laravel Cloud leave TRUSTED_PROXIES empty.");
            }
        }

        TrustProxies::at($proxies);
        TrustProxies::withHeaders(
            Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO,
        );
    }

    /**
     * Turn Passport into an OpenID Connect provider: OIDC scopes, the id_token response
     * type, the authorization code grant with the qiick profile, and the consent page.
     */
    protected function configureOpenIdConnect(): void
    {
        Passport::useClientModel(Client::class);
        Passport::encryptTokensUsing(static function (): string {
            $key = config('oidc.token_encryption_key');

            if (! is_string($key) || strlen($key) < 32) {
                throw new RuntimeException('Configure an independent OIDC_TOKEN_ENCRYPTION_KEY before serving OAuth tokens.');
            }

            return $key;
        });
        Gate::policy(Client::class, ApplicationPolicy::class);

        // Short-lived access tokens and sliding refresh (RFC 9700); env ISO 8601 durations (#163).
        Passport::tokensExpireIn(new DateInterval((string) config('oidc.access_token_ttl', 'PT1H')));
        Passport::refreshTokensExpireIn(new DateInterval((string) config('oidc.refresh_token_ttl', 'P30D')));

        Passport::tokensCan(OidcScopeEnum::descriptions());
        Passport::useAuthorizationServerResponseType(new IdTokenResponse);

        // RFC 9068 JWT access tokens, and the resource-server checks userinfo needs for them.
        Passport::useAccessTokenEntity(OidcAccessToken::class);
        $this->app->extend(ResourceServer::class, fn (): ResourceServer => new ResourceServer(
            $this->app->make(AccessTokenRepository::class),
            $this->app->make(AccessTokenKeyService::class)->publicKey(),
            $this->app->make(OidcAccessTokenValidator::class),
        ));

        // Replaces Passport's own authorization_code, refresh_token, client_credentials and device_code grants (same identifiers).
        $this->app->extend(AuthorizationServer::class, function (AuthorizationServer $authorizationServer): AuthorizationServer {
            $authCodeGrant = new OidcAuthCodeGrant(
                $this->app->make(AuthCodeRepository::class),
                $this->app->make(RefreshTokenRepository::class),
                new DateInterval('PT10M'),
                $this->app->make(PendingAuthorizationService::class),
                $this->app->make(TokenFamilyService::class),
                $this->app->make(ResourceIndicatorService::class),
                $this->app->make(ActiveTokenUserService::class),
            );
            $authCodeGrant->setRefreshTokenTTL(Passport::refreshTokensExpireIn());

            $authorizationServer->enableGrantType($authCodeGrant, Passport::tokensExpireIn());

            $refreshTokenGrant = new OidcRefreshTokenGrant(
                $this->app->make(RefreshTokenRepository::class),
                $this->app->make(TokenFamilyService::class),
                $this->app->make(ResourceIndicatorService::class),
                $this->app->make(ActiveTokenUserService::class),
            );
            $refreshTokenGrant->setRefreshTokenTTL(Passport::refreshTokensExpireIn());

            $authorizationServer->enableGrantType($refreshTokenGrant, Passport::tokensExpireIn());

            // Agent and service principals (#317): active at use time, short-lived tokens.
            $authorizationServer->enableGrantType(
                new OidcClientCredentialsGrant(
                    $this->app->make(PrincipalDirectoryContract::class),
                    new DateInterval((string) config('oidc.agent_access_token_ttl', 'PT15M')),
                    $this->app->make(ResourceIndicatorService::class),
                ),
                Passport::clientCredentialsTokensExpireIn(),
            );

            if (Passport::$deviceCodeGrantEnabled && Route::has('passport.device')) {
                $deviceCodeGrant = new OidcDeviceCodeGrant(
                    $this->app->make(DeviceCodeRepository::class),
                    $this->app->make(RefreshTokenRepository::class),
                    new DateInterval('PT10M'),
                    route('passport.device'),
                    $this->app->make(TokenFamilyService::class),
                    $this->app->make(ResourceIndicatorService::class),
                    $this->app->make(ActiveTokenUserService::class),
                    5,
                );
                $deviceCodeGrant->setRefreshTokenTTL(Passport::refreshTokensExpireIn());
                $deviceCodeGrant->setIncludeVerificationUriComplete(true);
                $deviceCodeGrant->setIntervalVisibility(true);

                $authorizationServer->enableGrantType($deviceCodeGrant, Passport::tokensExpireIn());
            }

            return $authorizationServer;
        });

        Passport::authorizationView(function (array $parameters): Response {
            /** @var list<Scope> $scopes */
            $scopes = $parameters['scopes'];
            request()->session()->put(
                ConsumeOidcConsentMiddleware::EXPIRES_AT_SESSION_KEY,
                now()->addMinutes(config()->integer('session.lifetime'))->getTimestamp(),
            );

            // Passport only deserializes its own authorization request class. Tie
            // our extension to the same single-use consent token in the session.
            request()->session()->put(ResourceIndicatorService::CONSENT_SESSION_KEY, [
                'auth_token' => $parameters['authToken'],
                'resource' => request()->attributes->get(ResourceIndicatorService::AUTHORIZATION_ATTRIBUTE),
            ]);

            $client = $parameters['client'];
            $isDynamicallyRegistered = $client instanceof Client && $client->dynamicRegistration()->exists();
            $redirectUri = $isDynamicallyRegistered ? request()->input('redirect_uri', $client->redirect_uris[0] ?? null) : null;

            return Inertia::render('oauth/authorize', [
                'clientName' => $client->name,
                'isDynamicallyRegistered' => $isDynamicallyRegistered,
                'redirectHost' => is_string($redirectUri) ? parse_url($redirectUri, PHP_URL_HOST) : null,
                'resource' => request()->attributes->get(ResourceIndicatorService::AUTHORIZATION_ATTRIBUTE),
                'scopes' => array_map(fn (Scope $scope): array => [
                    'id' => $scope->id,
                    'description' => $scope->description,
                ], $scopes),
                'authToken' => $parameters['authToken'],
                'csrfToken' => csrf_token(),
            ])->toResponse(request());
        });

        // RFC 8628 device verification UI (Passport device grant).
        Passport::deviceUserCodeView(function (array $parameters): Response {
            return Inertia::render('oauth/device/user-code', [
                'userCode' => old('user_code', $parameters['request']->query('user_code')),
                'errors' => $parameters['request']->session()->get('errors')?->getBagMessages() ?? [],
            ])->toResponse($parameters['request']);
        });

        Passport::deviceAuthorizationView(function (array $parameters): Response {
            /** @var list<Scope> $scopes */
            $scopes = $parameters['scopes'];

            return Inertia::render('oauth/device/authorize', [
                'clientName' => $parameters['client']->name,
                'resource' => request()->attributes->get(ResourceIndicatorService::AUTHORIZATION_ATTRIBUTE),
                'scopes' => array_map(fn (Scope $scope): array => [
                    'id' => $scope->id,
                    'description' => $scope->description,
                ], $scopes),
                'authToken' => $parameters['authToken'],
                'csrfToken' => csrf_token(),
            ])->toResponse(request());
        });

        // OIDC Login/Logout / amr listeners are auto-discovered from app/Listeners
        // (manual Event::listen would register them twice and break sid preservation
        // during max_age / prompt=login re-authentication).
    }

    /**
     * Resolve the organisation perimeter from the subject or the product's explicit scope.
     */
    protected function configureActivityLogging(): void
    {
        Gate::policy(ActivityModel::class, ActivityPolicy::class);

        Activity::beforeLogging(function (ActivityModel $activity): void {
            $properties = collect($activity->properties ?? []);
            $subject = $activity->subject;
            $organisationId = app(ActivityOrganisationResolverService::class)->resolve(
                $subject,
                $properties->all(),
            );

            if ($organisationId !== null && $activity->organisation_id === null) {
                $activity->organisation_id = $organisationId;
            }

            if ($subject instanceof UserGroup) {
                // Keep the public identifier available after the group is permanently deleted.
                $properties->put('group_id', $subject->public_id);
            }

            $activity->properties = $properties->except('organisation_id');
        });
    }

    /** Scope directory details to managed organisations and preserve policy decisions for writes. */
    protected function bindManagedUser(): void
    {
        Route::bind('user', function (string $identifier, MatchedRoute $route): User {
            $field = $route->bindingFieldFor('user') ?? 'id';
            $name = $route->getName() ?? '';

            abort_if($field === 'subject' && ! Str::isUuid($identifier), 404);
            abort_if($field === 'id' && ! ctype_digit($identifier), 404);

            if (! str_starts_with($name, 'admin.users.') && ! str_starts_with($name, 'api.v1.users.')) {
                return User::query()->where($field, $identifier)->firstOrFail();
            }

            $actor = request()->user();
            abort_unless($actor instanceof User, 403);
            $action = $name === 'api.v1.users.show' ? 'manage' : 'read';

            return app(OrganisationPerimeterService::class)->visibleUsers($actor, $action)->where($field, $identifier)->firstOrFail();
        });
    }

    /**
     * The `api-key` guard: the user is the owner of the key AuthenticateApiKeyMiddleware put on
     * the request, and nobody on any request it did not authenticate.
     */
    protected function configureApiKeyGuard(): void
    {
        Auth::viaRequest('api-key', static function (Request $request): ?User {
            $apiKey = $request->attributes->get('apiKey');

            return $apiKey instanceof ApiKey ? $apiKey->owner : null;
        });
    }

    /**
     * Logs logins, logouts and failed login attempts in the `auth` log.
     */
    protected function registerAuthActivityListeners(): void
    {
        Event::listen(RecoveryCodeReplaced::class, function (RecoveryCodeReplaced $event): void {
            $request = request();

            if ($event->user instanceof User && $request->hasSession() && $request->routeIs('two-factor.login.store')) {
                $factors = app(StepUpProductContract::class)->factors($request, $event->user);
                app(FactorRecoveryService::class)->recordSignIn($request, $event->user, $factors);
            }
        });

        Event::listen(Login::class, function (Login $event): void {
            if (! $event->user instanceof User) {
                return;
            }

            activity()
                ->causedBy($event->user)
                ->useLog('auth')
                ->event('login')
                ->log('User logged in');

            app(WebhookDispatcherService::class)->dispatch(WebhookEventEnum::UserSignedIn, [
                'id' => $event->user->subject,
                'email' => $event->user->email,
            ]);
        });

        Event::listen(Logout::class, function (Logout $event): void {
            if (! $event->user instanceof User) {
                return;
            }

            activity()
                ->causedBy($event->user)
                ->useLog('auth')
                ->event('logout')
                ->log('User logged out');
        });

        Event::listen(Failed::class, function (Failed $event): void {
            $identifier = $event->credentials['email'] ?? null;

            activity()
                ->causedByAnonymous()
                ->useLog('auth')
                ->event('failed')
                ->withProperties([
                    // Never the typed value: people also type passwords and other people's addresses here.
                    'identifier_hash' => is_string($identifier) ? app(SignInIdentifierService::class)->hash($identifier) : null,
                ])
                ->log('Failed login attempt');
        });
    }
}
