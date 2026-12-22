<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\ImpersonationService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Impersonation is for read-only support. Authentication and sensitive reads
 * are unavailable even when their routes use safe HTTP methods.
 */
final class RestrictImpersonationMiddleware
{
    public function __construct(
        private readonly ImpersonationService $impersonationService,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->impersonationService->isImpersonating($request)) {
            return $next($request);
        }

        if ($request->isMethod('DELETE') && $request->routeIs('impersonation.destroy')) {
            return $next($request);
        }

        abort_if(! $request->isMethodSafe() || $request->routeIs(
            'passport.*',
            'oidc.end-session*',
            'passkey.*',
            'two-factor.*',
            'password.confirm*',
            'verification.verify',
            'access.step-up.*',
            'security.edit',
            'instance.security.edit',
            'sessions.index',
            'profile.export',
            'admin.activity-logs.export',
        ), 403);

        return $next($request);
    }
}
