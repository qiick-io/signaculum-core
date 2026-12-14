<?php

declare(strict_types=1);

/**
 * Browser defense headers for the Inertia/web stack.
 *
 * HSTS belongs on the reverse proxy. CSP is pragmatic for Vite; set a custom
 * policy here when needed. Signaculum has no AI voice input,
 * so the microphone stays blocked by default. The headers are always on: there is
 * no switch to turn them off.
 */
return [

    'x_frame_options' => 'DENY',

    'referrer_policy' => 'strict-origin-when-cross-origin',

    'permissions_policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',

    /*
    | Full Content-Security-Policy. Null = built from Vite-friendly defaults.
    */
    'csp' => null,

];
