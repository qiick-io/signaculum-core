<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class SetStrictTransportSecurityMiddleware
{
    /**
     * Apply the host's HSTS policy to browser and machine responses (RFC 6797 §7).
     * Read the transport scheme after Laravel has processed trusted proxy headers.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $maxAgeSeconds = config()->integer('http-basics.security.hsts.max_age_seconds', 0);

        if ($maxAgeSeconds > 0 && app()->isProduction() && $request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age='.$maxAgeSeconds);
        }

        return $response;
    }
}
