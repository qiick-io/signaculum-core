<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Actions\RevokeApplicationAccessAction;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ConnectedApplicationService;
use App\Support\InertiaFlashToast;
use App\Support\RequestText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → Connected apps: applications the user authorized, with access removal.
 */
final class ConnectedApplicationController extends Controller
{
    public function index(Request $request, ConnectedApplicationService $connectedApplicationService): Response
    {
        /** @var User $user */
        $user = $request->user();
        $encodedCursor = RequestText::from($request, 'cursor');
        $cursor = Cursor::fromEncoded($encodedCursor);

        abort_if($encodedCursor !== '' && ($cursor === null || validator($cursor->toArray(), [
            'client_id' => ['required', 'uuid'],
            'last_authorized_at' => ['required', 'date_format:Y-m-d H:i:s,Y-m-d H:i:s.u'],
            '_pointsToNextItems' => ['required', 'boolean'],
        ])->fails()), 404);

        $page = $connectedApplicationService->pageFor($user, cursor: $cursor ?? '');

        return Inertia::render('settings/connected-apps', [
            'applications' => $connectedApplicationService->applicationsForPage($user, $page),
            'pagination' => [
                'previous' => $page->previousPageUrl(),
                'next' => $page->nextPageUrl(),
                'total' => $connectedApplicationService->countFor($user),
            ],
        ]);
    }

    public function destroy(Request $request, string $clientId, RevokeApplicationAccessAction $revokeApplicationAccessAction): RedirectResponse
    {
        // oauth_clients.id is uuid; a garbage path segment must 404 before the lookup (#197).
        if (! Str::isUuid($clientId)) {
            abort(404);
        }

        /** @var User $user */
        $user = $request->user();

        $revokeApplicationAccessAction->execute($user, $clientId);

        InertiaFlashToast::flash('success', __('Access removed.'));

        return to_route('connected-applications.index');
    }
}
