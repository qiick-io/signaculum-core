<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Vite;
use Qiick\HttpBasics\Security\RequestCspNonceProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * Defense headers for every response, including unmatched 404/405 and machine doors.
 *
 * API, OIDC discovery and UserInfo stay baseline-only: nosniff, Referrer-Policy and
 * Permissions-Policy, without CSP or X-Frame-Options. Browser HTML keeps the full set.
 * A Content-Security-Policy already on the response is left unchanged.
 *
 * Pages of a signed-in person are never stored by the browser, so Back after a logout cannot show
 * them again. Responses that opt in to caching (branding images) keep their own policy.
 *
 * The request nonce covers both Vite assets and the inline theme bootstrap.
 */
final class SetSecurityHeadersMiddleware
{
    public function __construct(private readonly RequestCspNonceProvider $nonces) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $isMachineDoor = $this->isMachineDoor($request);

        if (! $isMachineDoor) {
            Vite::useCspNonce($this->nonces->nonceFor($request));
        }

        $wasSignedIn = Auth::guard('web')->check();
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set(
            'Referrer-Policy',
            (string) config('security.referrer_policy', 'strict-origin-when-cross-origin'),
        );
        $response->headers->set(
            'Permissions-Policy',
            (string) config('security.permissions_policy'),
        );

        if ($isMachineDoor) {
            return $response;
        }

        if (($wasSignedIn || Auth::guard('web')->check())
            && ! $response->headers->hasCacheControlDirective('public')
            && ! $response->headers->hasCacheControlDirective('max-age')) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        $response->headers->set(
            'X-Frame-Options',
            (string) config('security.x_frame_options', 'DENY'),
        );

        if (! $response->headers->has('Content-Security-Policy')) {
            $response->headers->set(
                'Content-Security-Policy',
                $this->contentSecurityPolicy($request),
            );
        }

        return $response;
    }

    /**
     * JSON and OIDC protocol doors stay without browser CSP or framing policy.
     */
    private function isMachineDoor(Request $request): bool
    {
        return $request->is(
            'api',
            'api/*',
            '.well-known/*',
            'oauth/userinfo',
            'oauth/token',
            'oauth/introspect',
            'oauth/revoke',
            'oauth/par',
            'oauth/device/code',
        );
    }

    /**
     * Build the default CSP, or return the configured CSP override verbatim.
     *
     * `frame-src` is omitted globally (browsers fall back to `default-src 'self'`).
     * Only the front-channel logout interstitial sets
     * `security.frontchannel_frame_origins` so those RP origins are allowed
     * on that page alone (OIDC Front-Channel Logout 1.0 §2).
     */
    private function contentSecurityPolicy(Request $request): string
    {
        $override = config('security.csp');

        if (is_string($override) && trim($override) !== '') {
            return trim($override);
        }

        $developmentServerOrigins = app()->isLocal() ? $this->originsOf([Vite::devServerUrl()]) : [];
        $developmentSocketOrigins = array_map(static fn (string $origin): string => 'ws'.substr($origin, 4), $developmentServerOrigins);

        $scriptSources = ["'nonce-".$this->nonces->nonceFor($request)."'", "'strict-dynamic'"];
        $styleSources = array_merge(["'self'", "'unsafe-inline'"], $developmentServerOrigins);
        $fontSources = array_merge(["'self'", 'data:'], $developmentServerOrigins);
        $imageSources = array_merge(["'self'", 'data:', 'blob:', 'https:'], $developmentServerOrigins);

        $directives = [
            "default-src 'self'",
            'script-src '.implode(' ', $scriptSources),
            'style-src '.implode(' ', $styleSources),
            'img-src '.implode(' ', array_unique($imageSources)),
            'font-src '.implode(' ', $fontSources),
            'connect-src '.implode(' ', ["'self'", ...$developmentServerOrigins, ...$developmentSocketOrigins]),
            "media-src 'self' blob:",
            "worker-src 'self' blob:",
            "frame-ancestors 'none'",
            "base-uri 'none'",
            "form-action 'self'",
            "object-src 'none'",
        ];

        $frameOrigins = $request->attributes->get('security.frontchannel_frame_origins');

        if (is_array($frameOrigins) && $frameOrigins !== []) {
            $allowedFrameOrigins = array_values(array_filter(
                $frameOrigins,
                static fn (mixed $origin): bool => is_string($origin) && $origin !== '',
            ));

            if ($allowedFrameOrigins !== []) {
                $directives[] = 'frame-src '.implode(' ', array_merge(["'self'"], $allowedFrameOrigins));
            }
        }

        return implode('; ', $directives);
    }

    /**
     * Reduce absolute http(s) URLs to CSP source origins (`scheme://host[:port]`).
     *
     * @param  list<mixed>  $urls
     * @return list<string>
     */
    private function originsOf(array $urls): array
    {
        $origins = [];

        foreach ($urls as $url) {
            if (! is_string($url)) {
                continue;
            }

            $scheme = parse_url($url, PHP_URL_SCHEME);
            $host = parse_url($url, PHP_URL_HOST);
            $port = parse_url($url, PHP_URL_PORT);

            if (! in_array($scheme, ['http', 'https'], true) || ! is_string($host) || $host === '') {
                continue;
            }

            $origins[] = $scheme.'://'.$host.(is_int($port) ? ':'.$port : '');
        }

        return $origins;
    }
}
