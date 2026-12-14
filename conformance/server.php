<?php

declare(strict_types=1);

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
$app->handleRequest(Request::capture());
