<?php

declare(strict_types=1);

namespace App\Services;

/** Applies one registration check at authorization, PAR and early authorization errors. */
final class OAuthRedirectUriService
{
    private const int MAX_HTTP_PORT = 65535;

    /**
     * RFC 8252 §§7.3 and 8.4 allow an OS-assigned port for an HTTP loopback redirect.
     * Compare the rest of the URI verbatim, including the host, path and query.
     *
     * @param  array<string>  $registeredRedirectUris
     */
    public static function hasRegisteredRedirectUri(array $registeredRedirectUris, string $redirectUri): bool
    {
        if (in_array($redirectUri, $registeredRedirectUris, true)) {
            return true;
        }

        $loopbackUri = self::withoutLoopbackPort($redirectUri);

        if ($loopbackUri === null) {
            return false;
        }

        foreach ($registeredRedirectUris as $registeredUri) {
            if ($loopbackUri === self::withoutLoopbackPort($registeredUri)) {
                return true;
            }
        }

        return false;
    }

    /** Match the literal authority before dropping the decimal port, without normalizing the URI. */
    private static function withoutLoopbackPort(string $redirectUri): ?string
    {
        if (preg_match('~\A(http://(?:localhost|127\.0\.0\.1|\[::1\]))(?::([0-9]+))?(?=[/?]|\z)~i', $redirectUri, $matches) !== 1) {
            return null;
        }

        if (isset($matches[2]) && (int) $matches[2] > self::MAX_HTTP_PORT) {
            return null;
        }

        return $matches[1].substr($redirectUri, strlen($matches[0]));
    }
}
