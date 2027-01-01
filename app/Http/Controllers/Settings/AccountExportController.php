<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AccountExportService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedJsonResponse;

/**
 * Settings → Profile: download a JSON export of the signed-in user's account data.
 */
final class AccountExportController extends Controller
{
    public function __invoke(Request $request, AccountExportService $accountExportService): StreamedJsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $filename = 'signaculum-account-export-'.now()->format('Y-m-d').'.json';

        return new StreamedJsonResponse(
            $accountExportService->exportFor($user, $request->session()->getId()),
            headers: ['Content-Disposition' => 'attachment; filename="'.$filename.'"'],
            encodingOptions: JSON_UNESCAPED_SLASHES,
        );
    }
}
