<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AccountOverviewService;
use App\Services\InstanceHealthService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Home: where a direct login to Signaculum lands.
 */
final class DashboardController extends Controller
{
    public function __invoke(Request $request, AccountOverviewService $accountOverviewService, InstanceHealthService $instanceHealthService): Response
    {
        /** @var User $user */
        $user = $request->user();
        $props = $accountOverviewService->overviewFor($user, $request->session()->getId());

        if ($user->isSuperAdmin()) {
            $props['instanceHealth'] = fn (): ?array => $instanceHealthService->snapshot();
        }

        return Inertia::render('dashboard', $props);
    }
}
