<?php

declare(strict_types=1);

namespace Tests;

/**
 * Base for Pest Browser tests: keeps real Vite tags so Playwright loads public/build.
 */
abstract class BrowserTestCase extends TestCase
{
    protected bool $usesViteAssets = true;
}
