<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Foundation\Application;

trait WithUpstreamOidcRoutes
{
    /**
     * Select a test bootstrap before Laravel creates the application.
     */
    public function createApplication(): Application
    {
        $previousBasePath = $_ENV['APP_BASE_PATH'] ?? null;
        $_ENV['APP_BASE_PATH'] = __DIR__.'/upstream-oidc';

        try {
            return parent::createApplication();
        } finally {
            if ($previousBasePath === null) {
                unset($_ENV['APP_BASE_PATH']);
            } else {
                $_ENV['APP_BASE_PATH'] = $previousBasePath;
            }
        }
    }
}
