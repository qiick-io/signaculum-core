<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\CommandPaletteSearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Session-authenticated command-palette record search.
 */
final class CommandPaletteSearchController extends Controller
{
    public function __invoke(
        Request $request,
        CommandPaletteSearchService $commandPaletteSearchService,
    ): JsonResponse {
        $validated = $request->validate([
            'query' => ['required', 'string', 'min:2', 'max:100'],
        ]);

        $user = $request->user();

        abort_unless($user !== null, 401);

        return response()->json([
            'groups' => $commandPaletteSearchService->search($user, $validated['query']),
        ]);
    }
}
