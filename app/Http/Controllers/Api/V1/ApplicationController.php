<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\CreateApplicationAction;
use App\Actions\RegenerateApplicationSecretAction;
use App\Data\ApplicationData;
use App\Data\ApplicationFilterData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Concerns\ValidatesSearchQueryTrait;
use App\Http\Resources\Api\V1\ApplicationResource;
use App\Models\Client;
use App\Rules\BackchannelLogoutUriRule;
use App\Rules\FrontchannelLogoutUriRule;
use App\Rules\RedirectUriRule;
use App\Services\ApplicationQueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Qiick\HttpBasics\Http\PaginationLinkHeaderBuilder;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin REST API: applications list/show/create/rotate secret.
 */
final class ApplicationController extends Controller
{
    use ValidatesSearchQueryTrait;

    /**
     * Query parameters the RFC 8288 `Link` header keeps, besides the page: the list's filters.
     * Anything else in the request (a token, a signature) is never echoed into the header.
     *
     * @var list<string>
     */
    private const array LIST_QUERY_PARAMETERS = ['search', 'sort', 'direction', 'per_page', 'registration_origin'];

    public function index(Request $request, ApplicationQueryService $applicationQueryService): Response
    {
        Gate::authorize('viewAny', Client::class);

        $validated = $request->validate(['registration_origin' => ApplicationFilterData::REGISTRATION_ORIGIN_RULES]);

        $perPage = min(
            max(1, (int) $request->integer('per_page', (int) config('api.default_per_page', 25))),
            (int) config('api.max_per_page', 100),
        );

        $filters = new ApplicationFilterData(
            search: $this->validatedSearch($request),
            sort: in_array($request->query('sort'), ApplicationQueryService::SORTABLE_COLUMNS, true)
                ? (string) $request->query('sort')
                : 'created_at',
            direction: $request->query('direction') === 'asc' ? 'asc' : 'desc',
            perPage: $perPage,
            registrationOrigin: $validated['registration_origin'] ?? null,
        );

        $applications = $applicationQueryService->paginate($filters);

        return PaginationLinkHeaderBuilder::addTo(ApplicationResource::collection($applications)->response(), $applications, config()->string('app.url'), self::LIST_QUERY_PARAMETERS);
    }

    public function show(Client $application): ApplicationResource
    {
        Gate::authorize('update', $application);

        return new ApplicationResource($application);
    }

    public function store(Request $request, CreateApplicationAction $createApplicationAction): JsonResponse
    {
        Gate::authorize('create', Client::class);

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'redirect_uris' => ['required', 'array', 'min:1'],
            'redirect_uris.*' => ['required', 'string', new RedirectUriRule],
            'post_logout_redirect_uris' => ['sometimes', 'array'],
            'post_logout_redirect_uris.*' => ['required', 'string', new RedirectUriRule(isPostLogoutRedirectUri: true)],
            'is_confidential' => ['required', 'boolean'],
            'is_first_party' => ['required', 'boolean'],
            'is_client_credentials_enabled' => ['sometimes', 'boolean'],
            'is_device_authorization_enabled' => ['sometimes', 'boolean'],
            'is_pushed_authorization_required' => ['sometimes', 'boolean'],
            'frontchannel_logout_uri' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'is_frontchannel_logout_session_required' => ['sometimes', 'boolean'],
            'backchannel_logout_uri' => ['bail', 'sometimes', 'nullable', 'string', 'max:2048', app(BackchannelLogoutUriRule::class)],
            'is_backchannel_logout_session_required' => ['sometimes', 'boolean'],
        ]);

        // One construction for both doors (#186): the admin form requests build the
        // payload here too, so a field added to ApplicationData cannot reach the web
        // form and silently miss the API.
        $applicationData = ApplicationData::fromValidated($validated);

        foreach (['redirect_uris' => $applicationData->redirectUris, 'post_logout_redirect_uris' => $applicationData->postLogoutRedirectUris ?? []] as $field => $uris) {
            if (ApplicationData::isUriListTooLong($uris)) {
                throw ValidationException::withMessages([$field => __('The list of redirect URIs is too long.')]);
            }
        }

        // Same normalisation and same rule as the admin form (StoreApplicationRequest),
        // so a URI is accepted or refused identically at both doors.
        if (($applicationData->frontchannelLogoutUri ?? '') !== '') {
            $message = FrontchannelLogoutUriRule::failureMessageFor($applicationData->frontchannelLogoutUri);

            if ($message !== null) {
                throw ValidationException::withMessages(['frontchannel_logout_uri' => $message]);
            }
        }

        $application = $createApplicationAction->execute($applicationData);

        $resource = (new ApplicationResource($application))->resolve();

        if (is_string($application->plainSecret)) {
            $resource['plain_text_secret'] = $application->plainSecret;
        }

        return response()->json(['data' => $resource], 201);
    }

    public function rotateSecret(
        Client $application,
        RegenerateApplicationSecretAction $regenerateApplicationSecretAction,
    ): JsonResponse {
        Gate::authorize('update', $application);

        $application = $regenerateApplicationSecretAction->execute($application);
        $resource = (new ApplicationResource($application))->resolve();

        if (is_string($application->plainSecret)) {
            $resource['plain_text_secret'] = $application->plainSecret;
        }

        return response()->json(['data' => $resource]);
    }
}
