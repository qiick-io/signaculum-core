<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;

trait WithUpstreamOidcRoutes
{
    /**
     * The OIDC provider reads the route switch when the application boots.
     */
    public function createApplication(): Application
    {
        $application = require Application::inferBasePath().'/bootstrap/app.php';

        $this->traitsUsedByTest = class_uses_recursive(static::class);
        $application->afterBootstrapping(LoadConfiguration::class, static function (Application $application): void {
            $application['config']->set('oidc.routes.enabled', true);
        });
        $application->make(Kernel::class)->bootstrap();

        return $application;
    }
}
