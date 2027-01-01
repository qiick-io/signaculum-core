<?php

declare(strict_types=1);

use App\Enums\ApiErrorCodeEnum;
use App\Http\Middleware\AcceptFormBodyAccessTokenMiddleware;
use App\Http\Middleware\AuthenticateApiKeyMiddleware;
use App\Http\Middleware\CaptureOrganisationBrandingMiddleware;
use App\Http\Middleware\ConvertEmptyStringsToNullMiddleware;
use App\Http\Middleware\EnsureApiKeyScopeMiddleware;
use App\Http\Middleware\EnsureOrganisationMfaIsSatisfiedMiddleware;
use App\Http\Middleware\EnsureUserIsActiveMiddleware;
use App\Http\Middleware\ExpireImpersonationMiddleware;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RestrictImpersonationMiddleware;
use App\Http\Middleware\SetLocaleMiddleware;
use App\Http\Middleware\SetSecurityHeadersMiddleware;
use App\Http\Middleware\SetStrictTransportSecurityMiddleware;
use App\Http\Middleware\StripBidirectionalControlsMiddleware;
use App\Http\Middleware\ThrottleApiAddressMiddleware;
use App\Http\Middleware\VerifyCsrfTokenMiddleware;
use App\Http\Responses\RenderHttpErrorResponse;
use App\Services\InstallEnvironmentGuardService;
use App\Services\Upgrade\LegacyMcpOAuthEnvironmentService;
use App\Support\DatabaseFailureLogService;
use App\Support\DuplicateValueError;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Auth\PasswordBroker;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Qiick\Access\Http\Middleware\EnsureTwoFactorIsEnabledMiddleware;
use Qiick\Access\Http\Middleware\EnsureUserHasPermissionMiddleware;
use Qiick\HttpBasics\RequestId\AssignRequestIdMiddleware;
use Qiick\HttpBasics\Security\SetSecurityHeadersMiddleware as PackageSetSecurityHeadersMiddleware;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// Take the snapshot before dotenv loads and before Artisan resolves command abbreviations.
$environment = Env::getRepository();
$runtimeKeys = [
    'APP_ENV', 'APP_KEY', 'APP_URL', 'LARAVEL_CLOUD',
    'DB_CONNECTION', 'DB_URL', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DB_SOCKET',
];
$hasRuntimeConfiguration = array_any($runtimeKeys, fn (string $key): bool => $environment->has($key));

$application = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api',
        then: function (): void {
            Route::middleware('api')->group(base_path('routes/oidc.php'));

            require base_path('routes/health.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Request id outermost, then package baseline headers, so unmatched 404/405 and
        // machine doors still carry X-Request-Id and nosniff (qiick/laravel-http-basics).
        $middleware->prepend(PackageSetSecurityHeadersMiddleware::class);
        $middleware->prepend(SetStrictTransportSecurityMiddleware::class);
        $middleware->prepend(AssignRequestIdMiddleware::class);

        $middleware->append(StripBidirectionalControlsMiddleware::class);
        $middleware->replace(ConvertEmptyStringsToNull::class, ConvertEmptyStringsToNullMiddleware::class);

        $middleware->alias([
            'permission' => EnsureUserHasPermissionMiddleware::class,
        ]);

        // Before route-model binding: a user without the permission learns nothing about which
        // records exist (403 for a missing id as for an existing one).
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsureUserHasPermissionMiddleware::class);

        // Before route-model binding too: an Admin API lookup of a missing record still counts
        // against the address throttle, so id guessing is throttled before any query.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsureApiKeyScopeMiddleware::class);
        $middleware->prependToPriorityList(before: EnsureApiKeyScopeMiddleware::class, prepend: AuthenticateApiKeyMiddleware::class);
        $middleware->prependToPriorityList(before: AuthenticateApiKeyMiddleware::class, prepend: ThrottleApiAddressMiddleware::class);
        $middleware->prependToPriorityList(before: ThrottleApiAddressMiddleware::class, prepend: SetLocaleMiddleware::class);

        // The UserInfo body token (RFC 6750 §2.2) must reach the header before Passport's guard reads it.
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: AcceptFormBodyAccessTokenMiddleware::class);

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state', 'locale', 'accessibility_high_contrast', 'accessibility_reduce_motion']);

        // Typed destructive confirmations compare the literal input (including surrounding
        // spaces) after authorization; TrimStrings would otherwise collapse them.
        // Submitted record ids and id lists must arrive as sent, so a padded id or a blank
        // value in place of a list gets a field error instead of being trimmed to a valid one.
        $middleware->trimStrings(except: [
            'confirmation',
            'typed_name',
            'user_id',
            'user_ids',
            'user_ids.*',
            'role_ids',
            'role_ids.*',
        ]);

        // RPs POST to end-session without a Signaculum CSRF cookie (OIDC RP-Initiated Logout §2).
        // Authorization-request POST exemption lives in VerifyCsrfTokenMiddleware (not a path
        // blanket: consent approve on the same URI must keep CSRF).
        $middleware->validateCsrfTokens(except: [
            'oauth/end-session',
        ]);

        $middleware->web(replace: [
            PreventRequestForgery::class => VerifyCsrfTokenMiddleware::class,
        ], append: [
            // After StartSession so a cookie-session logout still sees the signed-in user
            // and sends Cache-Control: no-store. Baseline nosniff / Referrer / Permissions
            // come from the package middleware prepended above.
            SetSecurityHeadersMiddleware::class,
            CaptureOrganisationBrandingMiddleware::class,
            // Before EnsureUserIsActive so an expired target restores the actor first.
            ExpireImpersonationMiddleware::class,
            RestrictImpersonationMiddleware::class,
            EnsureUserIsActiveMiddleware::class,
            SetLocaleMiddleware::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            EnsureTwoFactorIsEnabledMiddleware::class,
            EnsureOrganisationMfaIsSatisfiedMiddleware::class,
        ]);

        // Locale and Content-Language on the machine doors too, including their error responses.
        $middleware->api(append: [SetLocaleMiddleware::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->map(fn (UniqueConstraintViolationException $violation): Throwable => DuplicateValueError::fromViolation($violation, request()));

        // The reset form answers a repeated request like the first one, so it does not reveal the account.
        $exceptions->dontReportWhen(fn (Throwable $exception): bool => $exception instanceof UniqueConstraintViolationException
            && DuplicateValueError::isConcurrentPasswordReset($exception));
        $exceptions->render(fn (UniqueConstraintViolationException $violation, Request $request): ?Response => DuplicateValueError::isConcurrentPasswordReset($violation)
            ? app(SuccessfulPasswordResetLinkRequestResponse::class, ['status' => PasswordBroker::RESET_LINK_SENT])->toResponse($request)
            : null);

        $exceptions->report(function (Throwable $exception): ?bool {
            $context = DatabaseFailureLogService::context($exception);

            if ($context === null) {
                return null;
            }

            Log::error('Database operation failed.', $context);

            return false;
        });

        // The framework's message names the model class.
        $exceptions->map(fn (ModelNotFoundException $exception): NotFoundHttpException => new NotFoundHttpException(__('api_errors.not_found'), $exception));

        $exceptions->dontFlash(['setup_token', 'typed_name', 'assertion', 'code', 'recovery_code']);

        $isMachineDoor = static fn (Request $request): bool => $request->is('api', 'api/*', 'mcp', 'mcp/*');
        $isJsonDoor = static fn (Request $request): bool => $isMachineDoor($request)
            || $request->is('oauth/userinfo', 'oauth/token', 'oauth/device/code', 'oauth/introspect', 'oauth/revoke', 'oauth/par', '.well-known/*');

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $isJsonDoor($request) || $request->expectsJson(),
        );

        // A POSTed authorization request that needs a login (guest, prompt=login, max_age) has
        // already stored its GET form as the intended URL. Laravel's default redirect()->guest()
        // would overwrite it with the Referer for any non-GET request: an open redirect after login.
        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if (! $request->isMethod('POST') || ! $request->is('oauth/authorize') || $request->expectsJson()) {
                return null;
            }

            return redirect()->route('login');
        });

        // RFC 6750 §3: a protected resource answers a missing or bad token with a challenge.
        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if (! $request->is('oauth/userinfo')) {
                return null;
            }

            return response()
                ->json(['error' => 'invalid_token'], 401)
                ->header('WWW-Authenticate', 'Bearer error="invalid_token"');
        });

        // RFC 6749 §5.2: a token request the server cannot read is an `invalid_request`.
        $exceptions->render(function (BadRequestHttpException $exception, Request $request) {
            if (! $request->is('oauth/token', 'oauth/device/code')) {
                return null;
            }

            return response()->json([
                'error' => 'invalid_request',
                'error_description' => 'The request body could not be read.',
            ], 400, ['Cache-Control' => 'no-store']);
        });

        $exceptions->render(function (HttpExceptionInterface $exception, Request $request) {
            return RenderHttpErrorResponse::render($exception, $request);
        });

        $exceptions->render(fn (Throwable $fault, Request $request) => RenderHttpErrorResponse::renderFault($fault, $request));

        /*
         * Fleet API error code standard: one mapping, one render hook. Laravel renders its own
         * JSON (message, field errors, rate-limit headers); the final-response callback below
         * only adds `error`, and leaves an existing RFC 6750 `error` key untouched.
         */
        $exceptions->render(function (Throwable $exception, Request $request) use ($exceptions, $isMachineDoor): null {
            if (! $isMachineDoor($request)) {
                return null;
            }

            $errorCode = ApiErrorCodeEnum::forException($exception);

            $exceptions->respond(static function (Response $response, Throwable $thrown, Request $currentRequest) use ($errorCode, $isMachineDoor): Response {
                if (! $response instanceof JsonResponse
                    || $response->getStatusCode() < 400
                    || ! $isMachineDoor($currentRequest)) {
                    return $response;
                }

                $payload = $response->getData(true);

                if (! is_array($payload) || array_key_exists('error', $payload)) {
                    return $response;
                }

                return $response->setData([...$payload, 'error' => $errorCode->value]);
            });

            return null;
        });
    })->create();

$application->instance(
    InstallEnvironmentGuardService::RUNTIME_CONFIGURATION_BINDING,
    $hasRuntimeConfiguration,
);

$application->afterBootstrapping(
    RegisterProviders::class,
    static fn (Application $app) => LegacyMcpOAuthEnvironmentService::guardBoot(
        $app->runningInConsole() ? (new ArgvInput)->getFirstArgument() : null,
    ),
);

return $application;
