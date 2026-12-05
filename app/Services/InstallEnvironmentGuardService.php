<?php

declare(strict_types=1);

namespace App\Services;

use Dotenv\Dotenv;
use Dotenv\Exception\InvalidFileException;
use Illuminate\Support\Facades\File;

/** Detects hosts whose deployment configuration must be managed outside the local installer. */
final class InstallEnvironmentGuardService
{
    public const string RUNTIME_CONFIGURATION_BINDING = 'signaculum.install.has_runtime_configuration';

    public function hasProtectedConfiguration(?string $selectedEnvironment = null): bool
    {
        $hasConfiguration = app()->configurationIsCached() || File::exists(app()->environmentFilePath());

        if (! app()->bound(self::RUNTIME_CONFIGURATION_BINDING)
            || app(self::RUNTIME_CONFIGURATION_BINDING) !== false
            || strtolower($selectedEnvironment ?? '') === 'production'
            || ($hasConfiguration && (app()->isProduction() || config('app.env') === 'production'))) {
            return true;
        }

        foreach (array_unique([app()->environmentFilePath(), app()->environmentPath().DIRECTORY_SEPARATOR.'.env']) as $path) {
            if (! File::exists($path)) {
                continue;
            }

            try {
                $environment = Dotenv::parse(File::get($path));
            } catch (InvalidFileException) {
                return true;
            }

            if (strtolower($environment['APP_ENV'] ?? 'production') === 'production') {
                return true;
            }
        }

        return false;
    }
}
