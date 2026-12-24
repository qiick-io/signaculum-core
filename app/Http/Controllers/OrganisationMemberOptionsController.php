<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Concerns\ValidatesSearchQueryTrait;
use App\Models\Organisation;
use App\Models\OrganisationMembership;
use App\Models\User;
use App\Services\Access\OrganisationPerimeterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Searches the accounts that the actor may add to an organisation: the active users of their own
 * management perimeter who are not members yet. Anyone else joins by invitation.
 */
final class OrganisationMemberOptionsController extends Controller
{
    use ValidatesSearchQueryTrait;

    private const int RESULT_LIMIT = 20;

    public function __invoke(Request $request, Organisation $organisation, OrganisationPerimeterService $perimeter): JsonResponse
    {
        Gate::authorize('manageMembers', $organisation);

        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        return response()->json($perimeter->visibleUsers($actor, 'manage')
            ->where('is_active', true)
            ->whereNotIn('users.id', OrganisationMembership::query()->where('organisation_id', $organisation->id)->select('user_id'))
            ->matchingSearch($this->validatedSearch($request))
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')
            ->paginate(self::RESULT_LIMIT, ['id', 'first_name', 'last_name', 'email'])
            ->through(static fn (User $user): array => [
                'id' => $user->id,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'email' => $user->email,
            ]));
    }
}
