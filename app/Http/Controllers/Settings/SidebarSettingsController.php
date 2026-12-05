<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Instance → Sidebar: Signaculum ships a fixed IdP navigation (no module order editor).
 * This page explains that product exception; peers with sidebar_modules keep their form.
 */
final class SidebarSettingsController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('settings/sidebar');
    }
}
