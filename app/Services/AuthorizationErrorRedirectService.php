<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Client;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Passport\ClientRepository;
use Symfony\Component\HttpFoundation\Response;

/**
 * Redirects authorization errors to a registered client redirect URI.
 *
 * OIDC Core §3.1.2.6: when the End-User cannot be authenticated silently (or
 * another authorization error applies), the Authorization Server returns the
 * error to the client's `redirect_uri` with `state`. RFC 9207 adds `iss`.
 * Unknown, revoked, or unregistered `redirect_uri` → HTTP 401 (no open redirect).
 */
final class AuthorizationErrorRedirectService
{
    public function __construct(
        private readonly ClientRepository $clientRepository,
    ) {}

    /**
     * @param  non-empty-string  $error  OIDC error code (e.g. `login_required`, `interaction_required`)
     */
    public function redirect(Request $request, string $error): RedirectResponse|Response
    {
        $clientId = $request->input('client_id');
        $redirectUri = $request->input('redirect_uri');

        if (! is_string($clientId) || $clientId === '' || ! is_string($redirectUri) || $redirectUri === '') {
            abort(401);
        }

        $client = $this->clientRepository->findActive($clientId);

        if (! $client instanceof Client || ! OAuthRedirectUriService::hasRegisteredRedirectUri($client->redirect_uris, $redirectUri)) {
            abort(401);
        }

        $query = [
            'error' => $error,
            'iss' => (string) config('oidc.provider_issuer'),
        ];

        $state = $request->input('state');

        if (is_string($state) && $state !== '') {
            $query['state'] = $state;
        }

        $separator = str_contains($redirectUri, '?') ? '&' : '?';

        return redirect()->away($redirectUri.$separator.http_build_query($query));
    }
}
