<?php

declare(strict_types=1);

/**
 * Transport and browser defense headers.
 *
 * CSP is pragmatic for Vite; set a custom policy here when needed.
 * Signaculum has no AI voice input, so the microphone stays blocked by default.
 */
return [

    // Use 0 when the reverse proxy owns the header.
    'hsts_max_age_seconds' => filter_var(env('SECURITY_HSTS_MAX_AGE_SECONDS'), FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 0, 'default' => 31_536_000],
    ]),

    'x_frame_options' => 'DENY',

    'referrer_policy' => 'strict-origin-when-cross-origin',

    'permissions_policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',

    /*
    | Full Content-Security-Policy. Null = built from Vite-friendly defaults.
    */
    'csp' => null,

];
