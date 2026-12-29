<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;

$application = require dirname(__DIR__, 4).'/bootstrap/app.php';

// The OIDC provider reads the route switch during application boot.
$application->afterBootstrapping(LoadConfiguration::class, static function (Application $application): void {
    $application['config']->set('oidc.routes.enabled', true);
});

return $application;
