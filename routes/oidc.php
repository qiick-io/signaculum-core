<?php

declare(strict_types=1);

use App\Http\Controllers\Oidc\ClientRegistrationController;
use App\Http\Controllers\Oidc\DiscoveryController;
use App\Http\Controllers\Oidc\IntrospectionController;
use App\Http\Controllers\Oidc\JwksController;
use App\Http\Controllers\Oidc\PushedAuthorizationRequestController;
use App\Http\Controllers\Oidc\RevokeTokenController;
use App\Http\Controllers\Oidc\UserinfoController;
use App\Http\Middleware\AcceptFormBodyAccessTokenMiddleware;
use App\Policies\DynamicClientRegistrationPolicy;
use Illuminate\Support\Facades\Route;
use Qiick\HttpBasics\Http\ThrottleRequestsWithRateLimitHeadersMiddleware;

/*
 * OpenID Connect endpoints on top of Passport's `/oauth/authorize` and `/oauth/token`.
 * Loaded with the stateless `api` middleware group and no URL prefix (bootstrap/app.php).
 */
Route::get('.well-known/openid-configuration', DiscoveryController::class)->name('oidc.discovery');
Route::get('.well-known/jwks.json', JwksController::class)->name('oidc.jwks');

if (app(DynamicClientRegistrationPolicy::class)->isEnabled()) {
    Route::post('oauth/register', ClientRegistrationController::class)
        ->middleware(ThrottleRequestsWithRateLimitHeadersMiddleware::using('oidc-registration'))
        ->name('oidc.register');
}

Route::match(['get', 'post'], 'oauth/userinfo', UserinfoController::class)
    ->middleware([AcceptFormBodyAccessTokenMiddleware::class, 'auth:api'])
    ->name('oidc.userinfo');

Route::post('oauth/introspect', IntrospectionController::class)
    ->middleware(ThrottleRequestsWithRateLimitHeadersMiddleware::using('oidc-introspect'))
    ->name('oidc.introspect');

Route::post('oauth/revoke', RevokeTokenController::class)
    ->middleware(ThrottleRequestsWithRateLimitHeadersMiddleware::using('oidc-token'))
    ->name('oidc.revoke');

Route::post('oauth/par', PushedAuthorizationRequestController::class)
    ->middleware(ThrottleRequestsWithRateLimitHeadersMiddleware::using('oidc-token'))
    ->name('oidc.par');
