<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Exceptions\SecondFactorUnavailableException;
use App\Http\Middleware\HandleInertiaRequests;
use App\Support\InertiaFlashToast;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Web 403 / 404 / 500 / 503 as one Inertia error page (app-ui `error-pages.md`).
 *
 * An expired page (419) goes back to where the person was, with a message.
 * Guests on a 404 are sent to login so a missing URL does not reveal what exists.
 * JSON / OIDC clients keep Laravel's default payload. A 403 with a known cause carries a
 * `reason` key so the page explains it instead of the generic "no permission" copy.
 */
final class RenderHttpErrorResponse
{
    /**
     * @var list<int>
     */
    private const RENDERABLE_STATUSES = [403, 404, 500, 503];

    /** A page whose CSRF token is no longer valid, after a new sign-in or an expired session. */
    private const int PAGE_EXPIRED = 419;

    /**
     * An unexpected fault as the same 500 page. Laravel turns it into an HTTP exception only after
     * the render callbacks, so without this the person sees the framework's own page.
     */
    public static function renderFault(Throwable $fault, Request $request): ?Response
    {
        // Laravel answers these itself; with debug on, its own page shows the fault.
        if (app()->hasDebugModeEnabled() || $fault instanceof HttpExceptionInterface || $fault instanceof AuthenticationException
            || $fault instanceof ValidationException || $fault instanceof HttpResponseException) {
            return null;
        }

        try {
            return self::render(new HttpException(500, previous: $fault), $request);
        } catch (Throwable $secondFault) {
            // The page reads the settings and the person's permissions: not with the database down.
            report($secondFault);

            return null;
        }
    }

    public static function render(HttpExceptionInterface $exception, Request $request): ?Response
    {
        $status = $exception->getStatusCode();

        if ($status === self::PAGE_EXPIRED && ! self::shouldUseDefaultResponse($request)) {
            InertiaFlashToast::flash('warning', __('The page expired. Try again.'));

            return redirect()->back(303);
        }

        if (! in_array($status, self::RENDERABLE_STATUSES, true)) {
            return null;
        }

        if (self::shouldUseDefaultResponse($request)) {
            return null;
        }

        if ($status === 500 && app()->hasDebugModeEnabled()) {
            return null;
        }

        if ($status === 404 && $request->user() === null) {
            // Public branding assets (login logos) must return a real 404, not a login redirect.
            if ($request->routeIs('branding.show', 'organisations.branding.show')) {
                return null;
            }

            return redirect()->guest(route('login'));
        }

        self::shareInertiaProps($request);

        $homeUrl = $request->user() !== null
            ? route('dashboard')
            : route('login');

        return Inertia::render('errors/error-page', [
            'status' => $status,
            'homeUrl' => $homeUrl,
            'reason' => $exception instanceof SecondFactorUnavailableException ? 'secondFactorUnavailable' : null,
        ])->toResponse($request)->setStatusCode($status);
    }

    /**
     * Share HandleInertiaRequests props so AppLayout has auth after a model-binding 404.
     */
    private static function shareInertiaProps(Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }

        Inertia::share(app(HandleInertiaRequests::class)->share($request));
    }

    private static function shouldUseDefaultResponse(Request $request): bool
    {
        return $request->is('api', 'api/*', 'mcp', 'mcp/*')
            || $request->is('.well-known/*')
            || $request->is('oauth/userinfo', 'oauth/token', 'oauth/device/code', 'oauth/introspect', 'oauth/revoke', 'oauth/par', 'oauth/register')
            || $request->expectsJson();
    }
}
