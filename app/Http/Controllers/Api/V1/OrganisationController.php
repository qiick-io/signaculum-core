<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\CreateOrganisationAction;
use App\Data\OrganisationData;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\OrganisationResource;
use App\Models\Organisation;
use App\Models\User;
use App\Rules\ReservedOrganisationSlugRule;
use App\Services\Access\OrganisationPerimeterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Qiick\HttpBasics\Http\PaginationLinkHeaderBuilder;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin REST API: organisations list/show/create.
 */
final class OrganisationController extends Controller
{
    /**
     * Query parameters the RFC 8288 `Link` header keeps, besides the page: the list's filters.
     * Anything else in the request (a token, a signature) is never echoed into the header.
     *
     * @var list<string>
     */
    private const array LIST_QUERY_PARAMETERS = ['search', 'per_page'];

    public function index(Request $request, OrganisationPerimeterService $perimeter): Response
    {
        Gate::authorize('viewAny', Organisation::class);

        $perPage = min(
            max(1, (int) $request->integer('per_page', (int) config('api.default_per_page', 25))),
            (int) config('api.max_per_page', 100),
        );

        /** @var User $actor */
        $actor = $request->user();
        $query = $perimeter->organisations($actor)->orderBy('name');

        $search = trim((string) $request->query('search', ''));

        if ($search !== '') {
            $like = $query->getModel()->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $term = '%'.$search.'%';
            $query->where(function ($builder) use ($like, $term): void {
                $builder->where('name', $like, $term)->orWhere('slug', $like, $term);
            });
        }

        $organisations = $query->paginate($perPage)->withQueryString();

        return PaginationLinkHeaderBuilder::addTo(OrganisationResource::collection($organisations)->response(), $organisations, config()->string('app.url'), self::LIST_QUERY_PARAMETERS);
    }

    public function show(Organisation $organisation): OrganisationResource
    {
        Gate::authorize('view', $organisation);

        return new OrganisationResource($organisation);
    }

    public function store(Request $request, CreateOrganisationAction $createOrganisationAction): JsonResponse
    {
        Gate::authorize('create', Organisation::class);

        /** @var User $creator */
        $creator = $request->user();

        abort_unless(app(OrganisationPerimeterService::class)->hasInstanceAccess($creator), 403);

        // Derive only when the client omitted slug; blank/null stay for validation.
        if (! $request->exists('slug')) {
            $request->merge(['slug' => OrganisationData::slugOrDerived(null, $request->input('name'))]);
        }

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'alpha_dash', 'unique:organisations,slug', new ReservedOrganisationSlugRule],
        ]);

        // One construction for both doors (#186): the web form requests build the
        // payload here too, so a field added to OrganisationData cannot reach the
        // settings page and silently miss the API.
        $organisation = $createOrganisationAction->execute(
            OrganisationData::fromValidated($validated),
            $creator,
        );

        return (new OrganisationResource($organisation))
            ->response()
            ->setStatusCode(201);
    }
}
