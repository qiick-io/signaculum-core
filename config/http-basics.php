<?php

declare(strict_types=1);

/*
 * qiick/laravel-http-basics: only the keys Signaculum overrides.
 * Missing top-level keys come from the package via mergeConfigFrom.
 *
 * OIDC discovery, JWKS, token and UserInfo URLs are machine doors even though
 * they are not under /api. They stay baseline-only (no CSP or X-Frame-Options).
 */

return [

    'api_routes' => [
        'api',
        'api/*',
        'mcp',
        'mcp/*',
        '.well-known',
        '.well-known/*',
        'oauth/userinfo',
        'oauth/token',
        'oauth/introspect',
        'oauth/revoke',
        'oauth/par',
        'oauth/register',
        'oauth/device/code',
    ],

];
