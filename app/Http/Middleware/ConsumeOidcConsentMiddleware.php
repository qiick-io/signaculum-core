<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Laravel\Passport\Exceptions\InvalidAuthTokenException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Atomically consumes one end-user consent decision before Passport completes the authorization
 * request (OIDC Core §3.1.2.4). A database lock is shared even with local or cookie sessions.
 */
final class ConsumeOidcConsentMiddleware
{
    public const string EXPIRES_AT_SESSION_KEY = 'oidcConsentExpiresAt';

    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->session();
        $authToken = $request->input('auth_token');
        $sessionToken = $session->get('authToken');

        // Passport still handles missing or invalid consent tokens and the RP authorization POST.
        if (! is_string($authToken) || $authToken === '' || ! is_string($sessionToken)
            || ! hash_equals($sessionToken, $authToken) || $request->user('web') === null) {
            return $next($request);
        }

        $expiresAt = $session->pull(self::EXPIRES_AT_SESSION_KEY);
        $now = now()->getTimestamp();
        $claimStore = Cache::store('database')->getStore();

        // Keep the claim until the form expires. A stale session can outlive the winning request.
        if (! is_int($expiresAt) || $expiresAt <= $now
            || ! $claimStore instanceof DatabaseStore
            || $claimStore->lock('oidc:consent:'.hash('sha256', $authToken), $expiresAt - $now)->get() !== true
            || $expiresAt <= now()->getTimestamp()) {
            $session->forget(['authToken', 'authRequest']);

            throw InvalidAuthTokenException::different();
        }

        return $next($request);
    }
}
