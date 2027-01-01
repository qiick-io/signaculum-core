<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\CreateAgentAction;
use App\Actions\SuspendAgentAction;
use App\Enums\PrincipalTypeEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreAgentRequest;
use App\Http\Requests\Concerns\ValidatesSearchQueryTrait;
use App\Http\Resources\AgentResource;
use App\Models\Principal;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;
use App\Support\InertiaFlashToast;
use App\Support\LiteralSearch;
use App\Support\RequestText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin → Agents (#317): list, create and suspend agent and service principals, each with its
 * own client_credentials client. The client secret is flashed once after creation.
 */
final class AgentController extends Controller
{
    use ValidatesSearchQueryTrait;

    private const int PAGE_SIZE = 20;

    private const int ORGANISATION_OPTION_LIMIT = 20;

    private const int ORGANISATION_COUNT_LIMIT = 1000;

    public function index(Request $request, OrganisationPerimeterService $perimeter): Response
    {
        Gate::authorize('viewAny', Principal::class);

        /** @var User $actor */
        $actor = $request->user();
        $organisations = $perimeter->organisations($actor, 'manage');

        $agents = Principal::query()
            ->whereIn('type', PrincipalTypeEnum::agentValues())
            ->whereIn('organisation_id', $organisations->select('organisations.id'));
        $encodedCursor = RequestText::from($request, 'cursor');
        $cursor = Cursor::fromEncoded($encodedCursor);

        abort_if($encodedCursor !== '' && ($cursor === null || validator($cursor->toArray(), [
            'id' => ['required', 'uuid'],
            '_pointsToNextItems' => ['required', 'boolean'],
        ])->fails()), 404);

        // Principal IDs are public UUIDv7s, so this also follows creation order.
        $page = (clone $agents)->with(['organisation', 'owner', 'oauthClient'])
            ->orderByDesc('id')->cursorPaginate(self::PAGE_SIZE, cursor: $cursor ?? '');

        return Inertia::render('admin/agents/index', [
            'agents' => AgentResource::collection($page->getCollection())->resolve($request),
            'pagination' => [
                'previous' => $page->previousPageUrl(),
                'next' => $page->nextPageUrl(),
                'total' => $agents->count(),
            ],
            'types' => PrincipalTypeEnum::agentValues(),
            'issuedCredentials' => $request->session()->pull('issued_agent_credentials'),
        ]);
    }

    /** Search only the organisations in which the caller can create an agent. */
    public function organisationOptions(Request $request, OrganisationPerimeterService $perimeter): JsonResponse
    {
        Gate::authorize('create', Principal::class);

        /** @var User $actor */
        $actor = $request->user();
        $organisations = $perimeter->organisations($actor, 'manage');
        LiteralSearch::apply($organisations, ['name', 'slug'], $this->validatedSearch($request));
        $countQuery = (clone $organisations)->select('organisations.id')->limit(self::ORGANISATION_COUNT_LIMIT + 1)->toBase();
        $total = $countQuery->newQuery()->fromSub($countQuery, 'matching_organisations')->count();

        return response()->json([
            'data' => $organisations->orderBy('name')->orderBy('id')->limit(self::ORGANISATION_OPTION_LIMIT)->get(['id', 'name']),
            'total' => min($total, self::ORGANISATION_COUNT_LIMIT),
            'is_total_capped' => $total > self::ORGANISATION_COUNT_LIMIT,
        ]);
    }

    public function store(StoreAgentRequest $request, CreateAgentAction $createAgentAction): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $issuedAgent = $createAgentAction->execute($request->agentData(), $user);

        $request->session()->flash('issued_agent_credentials', [
            'client_id' => $issuedAgent->client->getKey(),
            'client_secret' => $issuedAgent->plainTextSecret,
        ]);
        InertiaFlashToast::flash('success', __('Agent created.'));

        return to_route('admin.agents.index');
    }

    public function destroy(Principal $agent, SuspendAgentAction $suspendAgentAction): RedirectResponse
    {
        Gate::authorize('delete', $agent);

        $suspendAgentAction->execute($agent);

        InertiaFlashToast::flash('success', __('Agent suspended.'));

        return to_route('admin.agents.index');
    }
}
