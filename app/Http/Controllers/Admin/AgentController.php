<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\CreateAgentAction;
use App\Actions\SuspendAgentAction;
use App\Enums\PrincipalTypeEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreAgentRequest;
use App\Http\Resources\AgentResource;
use App\Models\Organization;
use App\Models\Principal;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin → Agents (#317): list, create and suspend agent and service principals, each with its
 * own client_credentials client. The client secret is flashed once after creation.
 */
final class AgentController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Principal::class);

        // shortcut: every agent and organisation on one page; paginate when instances hold hundreds.
        $agents = Principal::query()
            ->whereIn('type', PrincipalTypeEnum::agentValues())
            ->with(['organisation', 'owner', 'oauthClient'])
            ->orderByDesc('created_at')
            ->get();

        return Inertia::render('admin/agents/index', [
            'agents' => AgentResource::collection($agents)->resolve($request),
            'organisations' => Organization::query()->orderBy('name')->get(['id', 'name']),
            'types' => PrincipalTypeEnum::agentValues(),
            'issuedCredentials' => $request->session()->pull('issued_agent_credentials'),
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
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Agent created.')]);

        return to_route('admin.agents.index');
    }

    public function destroy(Principal $agent, SuspendAgentAction $suspendAgentAction): RedirectResponse
    {
        Gate::authorize('delete', $agent);

        $suspendAgentAction->execute($agent);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Agent suspended.')]);

        return to_route('admin.agents.index');
    }
}
