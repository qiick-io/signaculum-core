<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Serves fleet settings pages that still show the shared empty state.
 */
final class SettingsPlaceholderController extends Controller
{
    /** @var list<string> */
    private const PAGES = [
        'sidebar',
        'performance',
        'roles',
        'permissions',
        'jobs',
        'system',
    ];

    public function __invoke(Request $request): Response
    {
        $page = $request->route('settingsPage');

        if (! is_string($page) || ! in_array($page, self::PAGES, true)) {
            throw new NotFoundHttpException;
        }

        return Inertia::render('settings/'.$page);
    }
}
