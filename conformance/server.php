<?php

declare(strict_types=1);

use App\Oidc\OidcAuthCodeGrant;
use App\Rules\BackchannelLogoutUriRule;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

// The suite runs its back-channel RP on loopback. Only this test entry point
// grants the exception. The public Laravel entry point never sets the binding.
$publicDirectory = dirname(__DIR__).'/public';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$file = is_string($path) ? realpath($publicDirectory.rawurldecode($path)) : false;

if ($file !== false && str_starts_with($file, $publicDirectory.'/') && is_file($file)) {
    return false;
}

define('LARAVEL_START', microtime(true));

require __DIR__.'/../vendor/autoload.php';

/** @var Application $app */
$app = require __DIR__.'/../bootstrap/app.php';
$app->instance(BackchannelLogoutUriRule::CONFORMANCE_BINDING, true);

// The OIDF plans omit PKCE and explicitly test a nonce-free code flow.
if (getenv('SIGNACULUM_CONFORMANCE_ALLOW_LEGACY_CODE_FLOW') === '1') {
    $app->instance(OidcAuthCodeGrant::CONFORMANCE_BINDING, true);
}

$app->handleRequest(Request::capture());
