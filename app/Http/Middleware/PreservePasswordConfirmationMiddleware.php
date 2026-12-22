<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Keeps shared identity confirmation separate from Fortify's password-only checks. */
final class PreservePasswordConfirmationMiddleware
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->session();
        $sessionId = $session->getId();
        $confirmedAt = $session->get('auth.password_confirmed_at');

        try {
            return $next($request);
        } finally {
            if ($session->getId() === $sessionId) {
                if ($confirmedAt === null) {
                    $session->forget('auth.password_confirmed_at');
                } else {
                    $session->put('auth.password_confirmed_at', $confirmedAt);
                }
            }
        }
    }
}
