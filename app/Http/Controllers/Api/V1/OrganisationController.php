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
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Admin REST API: organisations list/show/create.
 */
final class OrganisationController extends Controller
{
    public function index(Request $request, OrganisationPerimeterService $perimeter): AnonymousResourceCollection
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

        return OrganisationResource::collection($query->paginate($perPage)->withQueryString());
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

        // A slug derived from the name is validated like a typed one (unique, not reserved).
        $request->merge(['slug' => OrganisationData::slugOrDerived($request->input('slug'), $request->input('name'))]);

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
