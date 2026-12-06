<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\OrganisationBrandingService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Remembers the organisation UUID supplied in `organisation`
 * so login and consent can show that org's branding for the rest of the flow.
 */
final class CaptureOrganisationBrandingMiddleware
{
    public function __construct(
        private readonly OrganisationBrandingService $organisationBrandingService,
    ) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $this->organisationBrandingService->captureFromRequest($request);

        return $next($request);
    }
}
