<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\OidcReauthenticationService;
use App\Support\InertiaFlashToast;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Old email sign-in tabs must return to the MFA-capable login while step-up is pending. */
final readonly class RedirectEmailCodeDuringOrganisationStepUpMiddleware
{
    public function __construct(private OidcReauthenticationService $reauthenticationService) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->reauthenticationService->isOrganisationMfaRequired()) {
            return $next($request);
        }

        InertiaFlashToast::flash('error', __('auth.organisation_mfa_step_up'));

        return to_route('login');
    }
}
