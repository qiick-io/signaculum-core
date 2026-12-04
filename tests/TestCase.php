<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Fortify\Features;
use Laravel\Passport\Passport;

abstract class TestCase extends BaseTestCase
{
    /** @var list<string> The installed registry revision must survive concurrency test cleanup. */
    protected array $exceptTables = ['resource_grant_registry'];

    /**
     * When true (see {@see BrowserTestCase}), Playwright loads the built Vite assets.
     * Feature tests leave this false and stub Vite so they need no frontend build.
     */
    protected bool $usesViteAssets = false;

    /**
     * Passport signs access tokens with `storage/oauth-*.key`. They are git-ignored, so a
     * fresh checkout (and CI) generates them once on the first test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (! $this->usesViteAssets) {
            $this->withoutVite();
        }

        if (! file_exists(Passport::keyPath('oauth-private.key'))) {
            Artisan::call('passport:keys');
        }
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
